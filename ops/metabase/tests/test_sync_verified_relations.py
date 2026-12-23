"""Safety gates for Metabase relationship metadata changes."""

import importlib.util
import io
import json
import sys
import tempfile
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[1] / 'scripts' / 'sync-verified-relations.py'
sys.path.insert(0, str(SCRIPT.parent))
spec = importlib.util.spec_from_file_location('sync_verified_relations', SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class FakeAPI:
    def __init__(self, rows):
        self.rows = rows
        self.puts = []

    def post(self, path, payload):
        assert path == '/api/dataset'
        return {'status': 'completed', 'data': {'rows': [self.rows]}}

    def get(self, path):
        if path.startswith('/api/field/'):
            return {'semantic_type': None, 'fk_target_field_id': None}
        raise AssertionError(path)

    def put(self, path, payload):
        self.puts.append((path, payload))


FIELDS = {
    ('listings', 'user_id'): {'id': 12, 'semantic_type': None, 'fk_target_field_id': None},
    ('users', 'id'): {'id': 11, 'semantic_type': 'type/PK'},
}


class RelationSafetyTests(unittest.TestCase):
    def test_orphans_block_all_metadata_writes(self):
        api = FakeAPI([10, 8, 1])
        with patch.object(module, 'RELATIONS', (('listings', 'user_id', 'users'),)), \
             patch.object(module, 'metadata_fields', return_value=FIELDS):
            with self.assertRaisesRegex(RuntimeError, 'Orphan records'):
                module.plan(api)
        self.assertEqual(api.puts, [])

    def test_unobserved_relationship_is_skipped(self):
        api = FakeAPI([10, 0, 0])
        with patch.object(module, 'RELATIONS', (('listings', 'user_id', 'users'),)), \
             patch.object(module, 'metadata_fields', return_value=FIELDS), \
             redirect_stdout(io.StringIO()):
            self.assertEqual(module.plan(api), [])

    def test_verified_relationship_plans_exact_target(self):
        api = FakeAPI([10, 8, 0])
        with patch.object(module, 'RELATIONS', (('listings', 'user_id', 'users'),)), \
             patch.object(module, 'metadata_fields', return_value=FIELDS), \
             redirect_stdout(io.StringIO()):
            changes = module.plan(api)
        self.assertEqual(len(changes), 1)
        self.assertEqual(changes[0]['field_id'], 12)
        self.assertEqual(changes[0]['target_field_id'], 11)

    def test_rollback_refuses_concurrent_metadata_change(self):
        api = FakeAPI([10, 8, 0])
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'manifest.json'
            path.write_text(json.dumps({'source_database_id': 2, 'changes': [{
                'field_id': 12, 'target_field_id': 11,
                'before_semantic_type': None, 'before_target_field_id': None,
            }]}), encoding='utf-8')
            with self.assertRaisesRegex(RuntimeError, 'Rollback conflict'):
                module.rollback_manifest(api, path)
        self.assertEqual(api.puts, [])


if __name__ == '__main__':
    unittest.main()
