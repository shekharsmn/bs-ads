"""Configuration tests; no real services or production credentials required."""
import copy
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('db_proxy', Path(__file__).resolve().parents[1] / 'deployment/db_proxy.py')
proxy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proxy)


class ProxyConfigTest(unittest.TestCase):
    def test_network_identity_and_custom_bridge(self):
        network = {'Name': 'bs-ads-private', 'Driver': 'bridge', 'Id': 'abcdef1234567890',
                   'IPAM': {'Config': [{'Subnet': '172.23.0.0/16', 'Gateway': '172.23.0.1'}]}}
        self.assertEqual(proxy.network_settings(network)['bridge'], 'br-abcdef123456')
        network['Options'] = {'com.docker.network.bridge.name': 'bs-ads0'}
        self.assertEqual(proxy.network_settings(network)['bridge'], 'bs-ads0')
        for key, value in [('Name', 'another-app'), ('Driver', 'host')]:
            changed = {**network, key: value}
            with self.assertRaises(ValueError):
                proxy.network_settings(changed)
        network['IPAM']['Config'][0]['Subnet'] = '172.24.0.0/16'
        with self.assertRaises(ValueError):
            proxy.network_settings(network)

    def test_only_transport_changes_and_repeat_is_idempotent(self):
        source = '# local settings\nDB_DATABASE=bs_ads\nDB_PASSWORD="fixture $value"\nexport DB_HOST = localhost\nDB_SOCKET=/var/run/mysqld/mysqld.sock\nDB_HOST=duplicate\nAPP_KEY=fixture'
        result = proxy.proxy_environment(source)
        self.assertIn('DB_PASSWORD="fixture $value"\n', result)
        self.assertIn('DB_DATABASE=bs_ads\n', result)
        self.assertEqual(result.count('DB_HOST='), 1)
        self.assertIn('DB_SOCKET=\n', result)
        self.assertIn('DB_PORT=3307\n', result)
        self.assertEqual(proxy.proxy_environment(result), result)

    def test_mount_removal_keeps_unrelated_storage_and_services(self):
        definition = {'volumes': [{'type': 'bind', 'source': '/var/run/mysqld', 'target': '/var/run/mysqld'},
                                  {'type': 'volume', 'source': 'cache', 'target': '/app/bootstrap/cache'}],
                      'environment': {'DB_SOCKET': '/run/mysqld/mysqld.sock', 'OTHER': 'preserved'},
                      'ports': ['127.0.0.1:4280:80']}
        config = {'services': {name: copy.deepcopy(definition) for name in ['php', 'scheduler', 'worker-core', 'worker-shopify', 'web', 'other-app']},
                  'networks': {'private': {'external': True}}}
        result = proxy.remove_socket_mounts(copy.deepcopy(config))
        for name in ['php', 'scheduler', 'worker-core', 'worker-shopify']:
            self.assertEqual(len(result['services'][name]['volumes']), 1)
            self.assertEqual(result['services'][name]['environment'], {'DB_SOCKET': '', 'OTHER': 'preserved'})
            self.assertEqual(result['services'][name]['ports'], definition['ports'])
        for name in ['web', 'other-app']:
            self.assertEqual(result['services'][name], config['services'][name])
        self.assertEqual(result['networks'], config['networks'])


if __name__ == '__main__':
    unittest.main()
