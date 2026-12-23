#!/usr/bin/env python3
"""Validate real source keys and map only verified Metabase foreign keys.

Dry run by default. This changes Metabase metadata, never the source database.
"""

import argparse
import json
import os
from pathlib import Path

from metabase_api import MetabaseAPI


SOURCE_DATABASE_ID = 2
RELATIONS = (
    ('categories', 'parent_id', 'categories'),
    ('locations', 'parent_id', 'locations'),
    ('listings', 'user_id', 'users'),
    ('listings', 'category_id', 'categories'),
    ('trade_offers', 'listing_id', 'listings'),
    ('trade_offers', 'from_user_id', 'users'),
    ('trade_offers', 'offer_listing_id', 'listings'),
    ('trades', 'offer_id', 'trade_offers'),
    ('trades', 'user_a_id', 'users'),
    ('trades', 'user_b_id', 'users'),
    ('trades', 'listing_a_id', 'listings'),
    ('trades', 'listing_b_id', 'listings'),
    ('user_conversations', 'listing_id', 'listings'),
    ('user_conversations', 'user_a_id', 'users'),
    ('user_conversations', 'user_b_id', 'users'),
    ('user_events', 'user_id', 'users'),
    ('recommendation_log', 'user_id', 'users'),
    ('recommendation_log', 'listing_id', 'listings'),
    ('payments', 'user_id', 'users'),
    ('wallet_transactions', 'user_id', 'users'),
    ('wallet_transactions', 'trade_id', 'trades'),
    ('wallet_transactions', 'listing_id', 'listings'),
    ('escrow_transactions', 'trade_id', 'trades'),
    ('escrow_transactions', 'user_id', 'users'),
    ('listing_ai_reviews', 'listing_id', 'listings'),
    ('listing_ai_reviews', 'user_id', 'users'),
)


def source_counts(api, table, column, target):
    # All identifiers come from the fixed literal contract above.
    sql = (
        f'SELECT COUNT(*) total, SUM(s.`{column}` IS NOT NULL) populated, '
        f'SUM(s.`{column}` IS NOT NULL AND d.id IS NULL) orphan '
        f'FROM `{table}` s LEFT JOIN `{target}` d ON s.`{column}` = d.id'
    )
    result = api.post('/api/dataset', {
        'database': SOURCE_DATABASE_ID,
        'type': 'native',
        'native': {'query': sql},
    })
    if result.get('status') != 'completed':
        raise RuntimeError(f'Source validation failed for {table}.{column}')
    rows = (result.get('data') or {}).get('rows') or []
    if len(rows) != 1 or len(rows[0]) != 3:
        raise RuntimeError(f'Unexpected validation shape for {table}.{column}')
    return tuple(int(value or 0) for value in rows[0])


def metadata_fields(api):
    database = api.get(f'/api/database/{SOURCE_DATABASE_ID}')
    if database.get('name') != 'Swaapin Production (read-only)' or database.get('engine') != 'mysql':
        raise RuntimeError('Unexpected source database')
    metadata = api.get(f'/api/database/{SOURCE_DATABASE_ID}/metadata?include_hidden=true')
    return {
        (table['name'], field['name']): field
        for table in metadata.get('tables', [])
        for field in table.get('fields', [])
    }


def plan(api):
    fields = metadata_fields(api)
    changes = []
    for table, column, target in RELATIONS:
        source = fields.get((table, column))
        parent = fields.get((target, 'id'))
        if not source or not parent or parent.get('semantic_type') != 'type/PK':
            raise RuntimeError(f'Missing source/primary-key metadata for {table}.{column} -> {target}.id')
        total, populated, orphan = source_counts(api, table, column, target)
        if orphan:
            raise RuntimeError(f'Orphan records prevent {table}.{column} -> {target}.id: {orphan}')
        if not populated:
            print(f'SKIP_UNOBSERVED={table}.{column}->{target}.id total={total}')
            continue
        current = (source.get('semantic_type'), source.get('fk_target_field_id'))
        desired = ('type/FK', parent['id'])
        if current == desired:
            print(f'ALREADY_MAPPED={table}.{column}->{target}.id populated={populated}')
            continue
        if current[1] is not None and current[1] != parent['id']:
            raise RuntimeError(f'Conflicting metadata for {table}.{column}')
        changes.append({
            'name': f'{table}.{column}->{target}.id',
            'field_id': source['id'],
            'before_semantic_type': current[0],
            'before_target_field_id': current[1],
            'target_field_id': parent['id'],
            'populated': populated,
        })
        print(f'VERIFIED={table}.{column}->{target}.id populated={populated} orphan=0')
    return changes


def save_manifest(path, changes):
    path = Path(path)
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    fd = os.open(path, flags, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as stream:
        json.dump({'source_database_id': SOURCE_DATABASE_ID, 'changes': changes}, stream, indent=2)
        stream.write('\n')
    os.chmod(path, 0o600)


def rollback(api, changes):
    for item in reversed(changes):
        api.put(f"/api/field/{item['field_id']}", {
            'semantic_type': item['before_semantic_type'],
            'fk_target_field_id': item['before_target_field_id'],
        })


def rollback_manifest(api, manifest_path):
    manifest = json.loads(Path(manifest_path).read_text(encoding='utf-8'))
    if manifest.get('source_database_id') != SOURCE_DATABASE_ID:
        raise RuntimeError('Rollback manifest belongs to another database')
    changes = manifest.get('changes')
    if not isinstance(changes, list):
        raise RuntimeError('Malformed rollback manifest')
    for item in changes:
        field = api.get(f"/api/field/{item['field_id']}")
        if (field.get('semantic_type'), field.get('fk_target_field_id')) != (
            'type/FK', item['target_field_id']
        ):
            raise RuntimeError(f"Rollback conflict for field {item['field_id']}")
    rollback(api, changes)
    for item in changes:
        field = api.get(f"/api/field/{item['field_id']}")
        if (field.get('semantic_type'), field.get('fk_target_field_id')) != (
            item['before_semantic_type'], item['before_target_field_id']
        ):
            raise RuntimeError(f"Rollback verification failed for field {item['field_id']}")
    print(f'RELATIONS_ROLLED_BACK={len(changes)}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Apply verified metadata changes')
    parser.add_argument('--manifest', help='Root-only rollback manifest; required with --apply')
    parser.add_argument('--rollback-manifest', help='Undo this script using its root-only manifest')
    args = parser.parse_args()
    if args.rollback_manifest:
        if args.apply or args.manifest:
            parser.error('--rollback-manifest cannot be combined with --apply or --manifest')
        rollback_manifest(MetabaseAPI(), args.rollback_manifest)
        return
    if args.apply != bool(args.manifest):
        parser.error('--apply and --manifest must be supplied together')
    api = MetabaseAPI()
    changes = plan(api)
    print(f'RELATIONS_TO_MAP={len(changes)}')
    if not args.apply:
        return
    save_manifest(args.manifest, changes)
    applied = []
    try:
        for item in changes:
            api.put(f"/api/field/{item['field_id']}", {
                'semantic_type': 'type/FK',
                'fk_target_field_id': item['target_field_id'],
            })
            applied.append(item)
    except Exception:
        rollback(api, applied)
        raise
    fields = metadata_fields(api)
    for table, column, target in RELATIONS:
        field = fields[(table, column)]
        if any(item['field_id'] == field['id'] for item in changes):
            if (field.get('semantic_type'), field.get('fk_target_field_id')) != (
                'type/FK', fields[(target, 'id')]['id']
            ):
                raise RuntimeError(f'Post-apply verification failed for {table}.{column}')
    print(f'RELATIONS_MAPPED={len(applied)}')


if __name__ == '__main__':
    main()
