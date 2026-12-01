"""Opt-in real MySQL/proxyd recovery test on Linux/WSL.

python3 tests/test_db_proxy_recovery.py --php /mnt/c/php/php.exe --fixture D:/code/bs-ads/tests/db_proxy_connection.php
Requires the existing mysql:8.0.46 local image. Uses only a new named container,
fixed loopback test ports and synthetic credentials. No production connection.
"""
import argparse
from pathlib import Path
import socket
import subprocess
import time
import uuid


def run(*args, **kwargs):
    return subprocess.run(args, check=True, capture_output=True, text=True, timeout=60, **kwargs)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--fixture', default=str(Path(__file__).with_name('db_proxy_connection.php')))
    args = parser.parse_args()
    for port in (43326, 43327):
        with socket.socket() as check:
            check.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            check.bind(('127.0.0.1', port))
    name = 'bs-ads-proxy-test-' + uuid.uuid4().hex[:10]
    proxy = worker = None
    created = False
    try:
        run('docker', 'run', '--pull=never', '-d', '--name', name,
            '-p', '127.0.0.1:43326:3306', '--memory=512m',
            '-e', 'MYSQL_RANDOM_ROOT_PASSWORD=yes', '-e', 'MYSQL_DATABASE=bs_ads_proxy_test',
            '-e', 'MYSQL_USER=bs_ads_proxy_test', '-e', 'MYSQL_PASSWORD=disposable-proxy-fixture',
            'mysql:8.0.46')
        created = True

        def ready():
            deadline = time.monotonic() + 90
            while time.monotonic() < deadline:
                # mysqladmin ping returns success once the server answers, even
                # with denied root authentication. Do not warm the test user's auth cache.
                probe = subprocess.run(['docker', 'exec', name, 'mysqladmin', '-h127.0.0.1', 'ping', '--silent'],
                                       capture_output=True, timeout=5)
                if probe.returncode == 0:
                    return
                time.sleep(1)
            raise RuntimeError('Disposable MySQL readiness timeout')

        ready()
        proxy = subprocess.Popen(['systemd-socket-activate', '-l', '127.0.0.1:43327',
                                  '/usr/lib/systemd/systemd-socket-proxyd', '127.0.0.1:43326'],
                                 stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        time.sleep(0.5)
        worker = subprocess.Popen([args.php, args.fixture], stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                  stderr=subprocess.PIPE, text=True)
        # A timeout is enforced by the enclosing test runner; the PDO connect is bounded too.
        if worker.stdout.readline().strip() != 'CONNECTED':
            raise RuntimeError(worker.stderr.read())
        original_pid = worker.pid
        run('docker', 'restart', name)
        ready()
        output, errors = worker.communicate('\n', timeout=15)
        assert worker.returncode == 0 and 'RECOVERED' in output, errors
        assert worker.pid == original_pid and proxy.poll() is None
        print('PASS: same Laravel process reconnected through the same proxyd process after MySQL restart.')
    finally:
        if worker and worker.poll() is None:
            worker.kill()
            worker.wait()
        if proxy:
            proxy.terminate()
            proxy.wait(timeout=5)
        if created:
            run('docker', 'rm', '-f', '-v', name)


if __name__ == '__main__':
    main()
