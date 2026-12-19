"""Run on Linux as root: python3 tests/test_deploy_prod.py.

All Docker/Git/database/network commands are fakes. Real file operations and
flock are confined to a temporary installation; no application is deployed.
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


FAKE = r'''#!/usr/bin/python3
import json, os, sys
from pathlib import Path
name = Path(sys.argv[0]).name
args = sys.argv[1:]
with open(os.environ['CALLS'], 'a') as log:
    log.write(json.dumps([name, *args]) + '\n')
if name == 'git':
    if 'symbolic-ref' in args:
        print(os.environ.get('BRANCH', 'main'))
        sys.exit(int(os.environ.get('DETACHED', '0')))
    elif 'pull' in args:
        mask = os.umask(0)
        os.umask(mask)
        if mask != 0o022:
            sys.exit('Git pull must create readable application source files')
        if os.environ.get('PULL_ADVANCES'):
            (Path(args[args.index('-C') + 1]) / '.deployment/pulled-fixture').touch()
        if os.environ.get('PULL_DIRTIES'):
            (Path(args[args.index('-C') + 1]) / '.deployment/pull-dirty-fixture').touch()
        sys.exit(int(os.environ.get('FAIL_PULL', '0')))
    elif 'rev-parse' in args:
        print('abcdef123456' if any(x.startswith('--short') for x in args) else
              ('b' * 40 if ('FETCH_HEAD' in args and os.environ.get('AHEAD')) or
               (os.environ.get('PULL_ADVANCES') and
                (Path(args[args.index('-C') + 1]) / '.deployment/pulled-fixture').exists()) else 'a' * 40))
    elif 'status' in args:
        if os.environ.get('FAIL_STATUS'):
            sys.exit(2)
        root = Path(args[args.index('-C') + 1])
        if os.environ.get('PULL_DIRTIES') and (root / '.deployment/pull-dirty-fixture').exists():
            print(' M source-changed-by-pull-hook.php')
        if os.environ.get('DIRTY'):
            print(' M tracked-source.php')
        if os.environ.get('UNTRACKED'):
            print('?? unexpected-source.php')
    elif 'diff' in args:
        if 'services/meta-ad-library-scraper' in args:
            sys.exit(int(os.environ.get('SCRAPER_CHANGED', '0')))
        sys.exit(int(os.environ.get('DIRTY', '0')))
elif name == 'mysqldump':
    print('-- fixture database backup')
    sys.exit(int(os.environ.get('FAIL_BACKUP', '0')))
elif name == 'curl' or name == 'sleep':
    pass
elif name in ('systemctl', 'ip', 'ss', 'systemd-analyze') and os.environ.get('PROXY_FIXTURE'):
    if name == 'systemctl' and 'is-active' in args:
        sys.exit(int(os.environ.get('FAIL_PROXY_HEALTH', '0')))
elif name == 'docker':
    if args[:2] == ['network', 'inspect'] and os.environ.get('PROXY_FIXTURE'):
        print(json.dumps([{'Name': 'bs-ads-private', 'Driver': 'bridge', 'Id': 'abcdef1234567890',
                           'IPAM': {'Config': [{'Subnet': '172.23.0.0/16', 'Gateway': '172.23.0.1'}]}}]))
    elif args[0] == 'buildx':
        if args[1] == 'inspect': sys.exit(1)
        if args[1] == 'build': sys.exit(int(os.environ.get('FAIL_BUILD', '0')))
    elif args[0] == 'inspect':
        print('\n'.join(['worker true false healthy'] * len(args[3:])))
    elif args[0] == 'compose':
        if 'exec' in args and args[-2:] == ['php', 'php'] and os.environ.get('PROXY_FIXTURE'):
            content = sys.stdin.read()
            if 'current_user()' in content:
                sys.exit(int(os.environ.get('FAIL_PROXY_AUTH', '0')))
        if 'config' in args and '--services' in args:
            if not os.environ.get('LEGACY_COMPOSE'):
                print('worker-shopify')
            if os.environ.get('SPLIT_COMPOSE'):
                print('worker-collection\nworker-reports')
        elif 'config' in args and '--format' in args:
            worker = {'image': 'previous', 'user': '33:33', 'cgroup_parent': 'bs-ads.slice'}
            config = {'services': {'worker-core': worker}}
            if any(arg.endswith('/override.json') for arg in args):
                override = json.loads(Path(next(arg for arg in args if arg.endswith('/override.json'))).read_text())
                for service in set(override['services']) | {'scraper'}:
                    config['services'][service] = {
                        **worker, **override['services'].get(service, {}),
                        'cpus': 0.75, 'mem_limit': '768m',
                        'deploy': {'resources': {'limits': {'cpus': '0.75', 'memory': '768m', 'pids': 128}}},
                    }
                config['volumes'] = override['volumes']
            print(json.dumps(config))
        elif 'config' in args and '--no-env-resolution' in args:
            print('services: {} # generated fixture')
        elif 'ps' in args and '-aq' in args:
            print('\n'.join('container' + str(i) for i, _ in enumerate(args[args.index('-aq') + 1:])))
        elif 'run' in args:
            if 'migrate' in args: sys.exit(int(os.environ.get('FAIL_MIGRATION', '0')))
            if 'config:cache' in args: sys.exit(int(os.environ.get('FAIL_CACHE', '0')))
            if 'shopify:replay-privacy' in args and os.environ.get('LEGACY_IMAGE'):
                sys.exit(1)
            if args[-2:] == ['php', 'php']:
                content = sys.stdin.read()
                if 'Refusing to deploy' in content:
                    if os.environ.get('FAIL_ENV'): sys.exit(1)
                    if not os.environ.get('NO_SCRAPER_TOKEN'):
                        print('SCRAPER_SERVICE_TOKEN=fixture-token')
    else:
        sys.exit('Unexpected Docker command')
else:
    sys.exit('Forbidden host service command: ' + name)
'''


@unittest.skipUnless(os.name == 'posix' and os.geteuid() == 0, 'Linux/root fixture required')
class DeploymentTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='bs-ads-script-test-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.state = self.root / '.deployment'
        self.state.mkdir()
        (self.root / 'backend').mkdir()
        (self.root / 'deployment').mkdir()
        for name in ['Dockerfile.php', 'Dockerfile.web']:
            (self.root / 'deployment' / name).write_text('fixture build file')
        for name in ['php.ini', 'fpm.conf']:
            (self.root / 'deployment' / name).write_text('fixture runtime')
        script = Path(__file__).resolve().parents[1] / 'deploy-prod.sh'
        shutil.copy2(script, self.root / 'deploy-prod.sh')
        for name in ['setup-db-proxy.sh', 'db_proxy.py', 'bs-ads-db-proxy.socket.template', 'bs-ads-db-proxy.service']:
            shutil.copy2(script.parent / 'deployment' / name, self.root / 'deployment' / name)
        self.units = self.root / 'units'
        self.units.mkdir()
        setup = self.root / 'deployment/setup-db-proxy.sh'
        setup.write_text(setup.read_text().replace('/etc/systemd/system', str(self.units)))
        for file in ['compose.yaml', 'runtime.env', 'scraper.env', 'Dockerfile.php', 'Dockerfile.web']:
            (self.state / file).write_text('original-' + file + '\n')
        (self.state / 'deployed-revision').write_text('b' * 40)
        (self.root / 'backend/.env').write_text('APP_ENV=production\n')
        (self.root / '.dockerignore').write_text('**/.env\n')
        self.bin = self.root / 'bin'
        self.bin.mkdir()
        for name in ['docker', 'git', 'mysql', 'mysqldump', 'curl', 'sleep', 'systemctl', 'pm2', 'service', 'pkill', 'killall', 'ip', 'ss', 'systemd-analyze']:
            path = self.bin / name
            path.write_text(FAKE)
            path.chmod(0o755)
        self.log = self.root / 'calls.jsonl'

    def run_script(self, mode='deploy', **env):
        result = subprocess.run(
            ['bash', str(self.root / 'deploy-prod.sh'), mode],
            env={**os.environ, 'PATH': str(self.bin) + ':' + os.environ['PATH'],
                 'CALLS': str(self.log), **env},
            stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=20,
        )
        self.calls = [json.loads(line) for line in self.log.read_text().splitlines()] if self.log.exists() else []
        self.output = result.stdout + result.stderr
        return result.returncode

    def matching(self, *words):
        return [call for call in self.calls if all(word in call for word in words)]

    def prepare_proxy(self, **env):
        return subprocess.run(['bash', str(self.root / 'deployment/setup-db-proxy.sh')],
                              env={**os.environ, 'PATH': str(self.bin) + ':' + os.environ['PATH'],
                                   'CALLS': str(self.log), 'PROXY_FIXTURE': '1', **env},
                              capture_output=True, text=True, timeout=20)

    def test_proxy_setup_restart_and_repeated_setup(self):
        result = self.prepare_proxy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.prepare_proxy().returncode, 0)
        self.assertEqual(self.run_script('restart', PROXY_FIXTURE='1'), 0, self.output)
        self.assertIn('DB_HOST=172.23.0.1', (self.root / 'backend/.env').read_text())
        self.assertFalse(self.matching('docker', 'buildx', 'build'))
        self.assertFalse(self.matching('artisan', 'migrate'))
        for call in self.matching('systemctl'):
            self.assertTrue(all(arg.startswith('bs-ads-db-proxy.') for arg in call[2:] if not arg.startswith('-')), call)
        self.assert_isolated()

    def test_proxy_auth_failure_removes_only_new_proxy_units(self):
        result = self.prepare_proxy(FAIL_PROXY_AUTH='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(list(self.units.iterdir()), [])
        self.assertFalse((self.state / 'db-proxy.json').exists())
        self.assertEqual((self.root / 'backend/.env').read_text(), 'APP_ENV=production\n')

    def test_proxy_failed_cutover_restores_socket_configuration(self):
        self.assertEqual(self.prepare_proxy().returncode, 0)
        self.assertNotEqual(self.run_script('restart', PROXY_FIXTURE='1', FAIL_CACHE='4'), 0)
        self.assertEqual((self.state / 'runtime.env').read_text(), 'original-runtime.env\n')
        self.assertEqual((self.state / 'compose.yaml').read_text(), 'original-compose.yaml\n')
        self.assertEqual((self.root / 'backend/.env').read_text(), 'APP_ENV=production\n')
        self.assertTrue(self.matching('artisan', 'up'))
        self.assert_isolated()

    def test_proxy_changed_units_stop_before_maintenance(self):
        self.assertEqual(self.prepare_proxy().returncode, 0)
        (self.units / 'bs-ads-db-proxy.socket').write_text('unexpected settings')
        self.assertNotEqual(self.run_script('restart', PROXY_FIXTURE='1'), 0)
        self.assertFalse(self.matching('artisan', 'down'))

    def assert_isolated(self):
        allowed = {'php', 'web', 'scheduler', 'worker-core', 'worker-audits', 'worker-library', 'worker-analysis', 'scraper', 'worker-shopify', 'worker-collection', 'worker-reports'}
        for call in self.matching('docker', 'compose'):
            if call == ['docker', 'compose', 'version']:
                continue
            self.assertIn('-p', call)
            self.assertEqual(call[call.index('-p') + 1], 'bs-ads')
            if 'stop' in call:
                self.assertLessEqual(set(call[call.index('stop') + 1:]), allowed)
            if 'up' in call and 'artisan' not in call:
                self.assertIn('--no-deps', call)
                self.assertLessEqual({x for x in call[call.index('up') + 1:] if not x.startswith('-')}, allowed)
            self.assertNotIn('down', call[:call.index('artisan')] if 'artisan' in call else call)
        self.assertFalse(any(call[0] in {'pm2', 'service', 'pkill', 'killall'} for call in self.calls))
        for call in self.matching('systemctl'):
            self.assertIn(call[1], {'daemon-reload', 'enable', 'disable', 'stop', 'is-active', 'is-enabled'})
            self.assertTrue(all(arg.startswith('bs-ads-db-proxy.') for arg in call[2:] if not arg.startswith('-')), call)
        self.assertFalse(self.matching('docker', 'prune'))
        self.assertNotIn('fixture-token', self.output)

    def test_deploy_builds_before_maintenance_and_backs_up_before_migrating(self):
        self.assertEqual(self.run_script(), 0, self.output)
        build = self.matching('docker', 'buildx', 'build')
        self.assertEqual(len(build), 2)  # Unchanged scraper is not rebuilt.
        down = self.matching('artisan', 'down')[0]
        backup = self.matching('mysqldump')[0]
        migrate = self.matching('artisan', 'migrate')[0]
        self.assertLess(self.calls.index(build[-1]), self.calls.index(down))
        self.assertLess(self.calls.index(backup), self.calls.index(migrate))
        self.assertLess(self.calls.index(migrate), self.calls.index(self.matching('artisan', 'shopify:replay-privacy')[0]))
        self.assertEqual(backup[-1], 'bs_ads')
        self.assertTrue(self.matching('artisan', 'config:cache'))
        self.assertTrue(self.matching('artisan', 'route:cache'))
        self.assertTrue(self.matching('artisan', 'view:cache'))
        self.assertTrue(self.matching('artisan', 'up'))
        pull = self.matching('git', 'pull')[0]
        self.assertIn('--ff-only', pull)
        self.assertIn('--no-rebase', pull)
        self.assertEqual(pull[-2:], ['origin', 'main'])
        self.assertLess(self.calls.index(pull), self.calls.index(build[0]))
        status = self.matching('git', 'status')[0]
        self.assertIn(':(exclude).deployment', status)
        self.assertEqual((self.state / 'scraper.env').read_text(), 'SCRAPER_SERVICE_TOKEN=fixture-token\n')
        releases = list((self.state / 'releases').iterdir())
        self.assertEqual(len(releases), 1)
        self.assertFalse((releases[0] / 'scraper.next.env').exists())
        self.assert_isolated()

    def test_restart_refreshes_existing_images_without_build_or_migration(self):
        self.assertEqual(self.run_script('restart', LEGACY_COMPOSE='1', LEGACY_IMAGE='1'), 0, self.output)
        self.assertFalse(self.matching('artisan', 'shopify:replay-privacy'))
        self.assertFalse(self.matching('docker', 'compose', 'up', 'worker-shopify'))
        self.assertFalse(self.matching('docker', 'buildx'))
        self.assertFalse(self.matching('mysqldump'))
        self.assertFalse(self.matching('artisan', 'migrate'))
        self.assertFalse(self.matching('git', 'pull'))
        self.assertTrue(self.matching('docker', 'up', '--force-recreate'))
        self.assertEqual((self.state / 'runtime.env').read_text(), 'APP_ENV=production\n')
        self.assert_isolated()

    def test_build_failure_does_not_pause_running_app(self):
        self.assertNotEqual(self.run_script(FAIL_BUILD='2'), 0)
        self.assertFalse(self.matching('artisan', 'down'))
        self.assertFalse(self.matching('docker', 'compose', 'stop'))
        self.assertEqual((self.state / 'compose.yaml').read_text(), 'original-compose.yaml\n')

    def test_pull_failure_wrong_branch_and_local_ahead_stop_before_build_or_maintenance(self):
        for settings in [{'FAIL_PULL': '1'}, {'BRANCH': 'feature/test'}, {'DETACHED': '1'}, {'AHEAD': '1'}]:
            with self.subTest(settings=settings):
                self.assertNotEqual(self.run_script(**settings), 0, self.output)
                self.assertFalse(self.matching('docker', 'buildx'))
                self.assertFalse(self.matching('artisan', 'down'))
                self.log.unlink(missing_ok=True)

    def test_new_revision_reloads_script_with_lock_and_pulls_once(self):
        self.assertEqual(self.run_script(PULL_ADVANCES='1'), 0, self.output)
        self.assertEqual(len(self.matching('git', 'pull')), 1)
        self.assertEqual(len(list((self.state / 'releases').iterdir())), 1)
        self.assert_isolated()

    def test_source_change_created_during_pull_stops_before_build_or_maintenance(self):
        self.assertNotEqual(self.run_script(PULL_DIRTIES='1'), 0, self.output)
        self.assertEqual(len(self.matching('git', 'status')), 2)
        self.assertFalse(self.matching('docker', 'buildx'))
        self.assertFalse(self.matching('artisan', 'down'))

    def test_migration_failure_restores_previous_config_without_reversing_database(self):
        self.assertNotEqual(self.run_script(FAIL_MIGRATION='42'), 0)
        self.assertTrue(self.matching('docker', 'up', '--force-recreate'))
        self.assertTrue(self.matching('artisan', 'up'))
        self.assertEqual((self.state / 'compose.yaml').read_text(), 'original-compose.yaml\n')
        self.assertEqual((self.state / 'runtime.env').read_text(), 'original-runtime.env\n')
        self.assertFalse(self.matching('rollback'))
        self.assert_isolated()

    def test_backup_failure_never_runs_migrations(self):
        self.assertNotEqual(self.run_script(FAIL_BACKUP='3'), 0)
        self.assertFalse(self.matching('artisan', 'migrate'))
        self.assertTrue(self.matching('artisan', 'up'))

    def test_cache_failure_after_migration_recovers_previous_services(self):
        self.assertNotEqual(self.run_script(FAIL_CACHE='4'), 0)
        self.assertTrue(self.matching('artisan', 'migrate'))
        self.assertTrue(self.matching('docker', 'up', '--force-recreate'))
        self.assertFalse(self.matching('artisan', 'rollback'))
        self.assertEqual((self.state / 'compose.yaml').read_text(), 'original-compose.yaml\n')

    def test_invalid_production_env_fails_before_maintenance_and_restores_runtime(self):
        self.assertNotEqual(self.run_script(FAIL_ENV='1'), 0)
        self.assertFalse(self.matching('artisan', 'down'))
        self.assertEqual((self.state / 'runtime.env').read_text(), 'original-runtime.env\n')

    def test_failed_health_check_recovers_previous_services(self):
        path = self.root / 'deploy-prod.sh'
        # Exercise deadline expiry immediately instead of waiting two minutes.
        path.write_text(path.read_text().replace('SECONDS + 120', 'SECONDS + 0'))
        self.assertNotEqual(self.run_script(), 0)
        self.assertTrue(self.matching('docker', 'up', '--force-recreate'))
        self.assertTrue(self.matching('docker', 'stop', 'worker-collection', 'worker-reports'))
        self.assertEqual((self.state / 'compose.yaml').read_text(), 'original-compose.yaml\n')

    def test_first_split_worker_deploy_compacts_after_backup_and_before_worker_start(self):
        self.assertEqual(self.run_script(), 0, self.output)
        calls = self.calls
        preview, apply = [i for i, call in enumerate(calls) if 'operations:compact-queues' in call]
        backup = next(i for i, call in enumerate(calls) if call[0] == 'mysqldump')
        start = next(i for i, call in enumerate(calls) if 'up' in call and 'worker-collection' in call)
        self.assertLess(preview, backup)
        self.assertLess(backup, apply)
        self.assertLess(apply, start)
        self.assertIn('--apply', calls[apply])
        release = next((self.state / 'releases').iterdir())
        definitions = json.loads((release / 'override.json').read_text())['services']
        self.assertIn('--queue=notifications,default', definitions['worker-core']['command'])
        self.assertIn('--queue=collection', definitions['worker-collection']['command'])
        self.assertIn('--queue=reports', definitions['worker-reports']['command'])
        self.assertEqual('970s', definitions['worker-library']['stop_grace_period'])
        self.assert_isolated()

    def test_restart_uses_existing_split_workers_without_compaction(self):
        self.assertEqual(self.run_script('restart', SPLIT_COMPOSE='1'), 0, self.output)
        self.assertTrue(self.matching('docker', 'up', 'worker-collection', 'worker-reports'))
        self.assertFalse(self.matching('artisan', 'operations:compact-queues'))

    def test_deploy_removes_existing_cpu_and_memory_caps(self):
        self.assertEqual(self.run_script(SPLIT_COMPOSE='1'), 0, self.output)
        compose = json.loads((self.state / 'compose.yaml').read_text())
        self.assertEqual(len(compose['services']), 11)
        for name, service in compose['services'].items():
            self.assertNotIn('cpus', service, name)
            self.assertNotIn('mem_limit', service, name)
            self.assertEqual(service['deploy']['resources']['limits'], {'pids': 128}, name)
            self.assertEqual(service['cgroup_parent'], 'bs-ads.slice', name)
        self.assertTrue(self.matching('docker', 'buildx', 'create', 'bs-ads-prod-builder-unlimited'))
        self.assertFalse(self.matching('docker', 'buildx', 'create', '--driver-opt'))

    def test_changed_scraper_gets_its_own_image(self):
        self.assertEqual(self.run_script(SCRAPER_CHANGED='1'), 0, self.output)
        self.assertEqual(len(self.matching('docker', 'buildx', 'build')), 3)
        self.assert_isolated()

    def test_dirty_tracked_code_is_rejected_before_building(self):
        self.assertNotEqual(self.run_script(DIRTY='1'), 0)
        self.assertFalse(self.matching('docker', 'buildx', 'build'))
        self.assertFalse(self.matching('artisan', 'down'))

    def test_untracked_source_is_rejected_before_building(self):
        self.assertNotEqual(self.run_script(UNTRACKED='1'), 0)
        self.assertFalse(self.matching('docker', 'buildx', 'build'))
        self.assertFalse(self.matching('artisan', 'down'))

    def test_source_status_failure_is_rejected_before_building(self):
        self.assertNotEqual(self.run_script(FAIL_STATUS='1'), 0)
        self.assertFalse(self.matching('docker', 'buildx', 'build'))
        self.assertFalse(self.matching('artisan', 'down'))

    def test_removing_scraper_token_clears_stale_runtime_secret(self):
        self.assertEqual(self.run_script('restart', NO_SCRAPER_TOKEN='1'), 0, self.output)
        self.assertEqual((self.state / 'scraper.env').read_text(), '')
        releases = list((self.state / 'releases').iterdir())
        self.assertEqual(len(releases), 1)
        self.assertFalse((releases[0] / 'scraper.next.env').exists())

    def test_concurrent_run_is_rejected(self):
        import fcntl
        with (self.state / 'deploy.lock').open('w') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.assertNotEqual(self.run_script(), 0)
        self.assertIn('Another BS Ads deployment', self.output)
        self.assertFalse(self.matching('artisan', 'down'))

    def test_spoofed_reload_marker_cannot_bypass_deployment_lock(self):
        import fcntl
        with (self.state / 'deploy.lock').open('w') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            result = subprocess.run(
                ['bash', '-c',
                 'export BS_ADS_PULL_PID=$$; exec 9>"$1"; exec bash "$2" deploy',
                 'spoof-reload', str(self.root / 'wrong.lock'),
                 str(self.root / 'deploy-prod.sh')],
                env={**os.environ, 'PATH': str(self.bin) + ':' + os.environ['PATH'],
                     'CALLS': str(self.log)},
                stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=20,
            )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Another BS Ads deployment', result.stdout + result.stderr)


if __name__ == '__main__':
    unittest.main()
