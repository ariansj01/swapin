#!/usr/bin/env python3
"""Keep default Metabase users on aggregate collection View access only.

Metabase OSS does not enforce column-level View data or Download restrictions.
Saved questions in the shared collection must remain aggregate-only; this
script does not replace a review of every saved question before adding users.
"""

import copy
import json
from datetime import datetime, timezone
from pathlib import Path

from metabase_api import MetabaseAPI

api = MetabaseAPI()
state = json.loads(Path('/opt/swaapin-metabase/dashboard-state.json').read_text())
if (len(state['dashboards']) != 15 or len(state['cards']) < 95
        or len(set(state['cards'].values())) != len(state['cards'])):
    raise SystemExit('Refusing unexpected Swaapin dashboard/question inventory')
collection_ids = {str(api.get(f'/api/dashboard/{dashboard_id}').get('collection_id'))
                  for dashboard_id in state['dashboards'].values()}
if len(collection_ids) != 1 or 'None' in collection_ids:
    raise SystemExit('Swaapin dashboards are not in one collection')
collection_id = collection_ids.pop()

graph = api.get('/api/collection/graph')
all_users = graph['groups'].get('1', {})
if all_users.get('root') not in ('read', 'write') or all_users.get(collection_id) not in ('read', 'write'):
    raise SystemExit('Refusing unexpected All Users permission state')
if all_users.get('root') == 'write' or all_users.get(collection_id) == 'write':
    backup_dir = Path('/opt/swaapin-metabase/backups/predeploy')
    backup_dir.mkdir(parents=True, mode=0o700, exist_ok=True)
    backup = backup_dir / ('collection-permissions-' + datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '.json')
    with backup.open('x') as stream:
        json.dump(graph, stream, sort_keys=True)
    backup.chmod(0o600)
    updated = copy.deepcopy(graph['groups'])
    updated['1']['root'] = 'read'
    updated['1'][collection_id] = 'read'
    api.put('/api/collection/graph', {'groups': updated, 'revision': graph['revision']})

after = api.get('/api/collection/graph')['groups'].get('1', {})
source = api.get('/api/permissions/graph')['groups']['1']['2']
if after.get('root') != 'read' or after.get(collection_id) != 'read':
    raise SystemExit('Collection permission verification failed')
if source.get('create-queries') not in (None, 'no'):
    raise SystemExit('All Users can create queries')
if api.get('/api/setting/enable-public-sharing') is not False:
    raise SystemExit('Public sharing is enabled')
print('ALL_USERS_ROOT=VIEW SWAAPIN_COLLECTION=VIEW NATIVE_QUERIES=NO PUBLIC_SHARING=OFF')
