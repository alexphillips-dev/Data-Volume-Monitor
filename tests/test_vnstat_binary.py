"""Linux integration tests against the exact bundled vnStat executables.

Only a temporary database is used. --initdb exits immediately; no daemon is
started and no live database or workload is modified.
"""
import json
import hashlib
import os
from pathlib import Path
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
import unittest
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
PHP = Path("/usr/bin/php8.3")


def active_package():
    manifest = ET.parse(ROOT / 'plugin/dvm.plg').getroot()
    return ROOT / 'packages' / next(entry.findtext('URL').rsplit('/', 1)[1]
        for entry in manifest.findall('FILE') if '/packages/vnstat-' in (entry.findtext('URL') or ''))


@unittest.skipUnless(sys.platform == "linux" and PHP.is_file(), "Requires Linux and native /usr/bin/php8.3")
class NativeVnstatTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="dvm-native-test-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / "db").mkdir()
        with tarfile.open(active_package()) as archive:
            for name, directory in (("vnstat", "bin"), ("vnstatd", "sbin"), ("vnstati", "bin")):
                binary = self.root / name
                binary.write_bytes(archive.extractfile(f"usr/{directory}/{name}").read())
                binary.chmod(0o755)
        self.config = self.root / "vnstat.conf"
        self.write_config(0)
        self.command("vnstatd", "--noadd", "--initdb", check=True)
        self.command("vnstat", "--add", "-i", "lo", check=True)
        self.db = self.root / "db/vnstat.db"
        with sqlite3.connect(self.db) as db:
            for table in ("hour", "day", "month", "year"):
                db.execute(f"INSERT INTO {table}(interface,date,rx,tx) VALUES(1,datetime('now','localtime'),0,0)")
        helper = ROOT / "source/usr/local/emhttp/plugins/dvm/include/dvm_threshold.php"
        self.runner = self.root / "evaluate.php"
        self.runner.write_text("<?php\nrequire " + json.dumps(str(helper)) + ";\n" + r'''
$runner = function ($command) use ($argv) {
    $command = str_replace('vnstat --config /etc/vnstat/vnstat.conf',
        escapeshellarg($argv[1]).' --config '.escapeshellarg($argv[2]), $command);
    exec($command, $lines, $status);
    return [implode("\n", $lines), $status];
};
echo dvm_threshold_evaluate($argv[3], $argv[4], $argv[5], $argv[6], $argv[7], $runner);
''')

    def write_config(self, unit_mode):
        self.config.write_text(f'DatabaseDir "{self.root / "db"}"\nPidFile "{self.root / "pid"}"\nUseLogging 0\nUnitMode {unit_mode}\n')

    def command(self, executable, *args, check=False):
        return subprocess.run([str(self.root / executable), "--config", str(self.config), *args],
                              text=True, capture_output=True, check=check, timeout=10)

    def evaluate(self, period="h", mode="rx", limit="1", unit="KB", iface="lo"):
        result = subprocess.run([str(PHP), str(self.runner), str(self.root / "vnstat"), str(self.config),
                                 iface, period, limit, unit, mode], text=True, capture_output=True, check=True, timeout=10)
        return result.stdout

    def set_usage(self, value):
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE interface SET rxtotal=?,txtotal=?", (value, value))
            for table in ("hour", "day", "month", "year"):
                db.execute(f"UPDATE {table} SET rx=?,tx=?", (value, value))

    def test_analytics_history_with_real_binary(self):
        self.set_usage(1234)
        with sqlite3.connect(self.db) as db:
            db.execute("INSERT INTO fiveminute(interface,date,rx,tx) VALUES(1,datetime('now','localtime'),1234,1234)")
        php = self.runner.read_text().replace('dvm_threshold.php', 'dvm_usage.php')
        self.runner.write_text(php.split('echo dvm_threshold_evaluate')[0] +
                               'echo json_encode(dvm_usage_history($argv[3], $argv[4], $runner));')
        for period in ('f', 'h', 'd', 'm'):
            with self.subTest(period=period):
                history = json.loads(self.evaluate(period))
                self.assertIsNotNone(history)
                self.assertFalse(history['sampleStale'])
                self.assertEqual(history['rows'][0]['rx'], 1234)
                self.assertEqual(history['rows'][0]['tx'], 1234)

    def test_all_packaged_executables_are_version_214(self):
        for name in ('vnstat', 'vnstatd', 'vnstati'):
            result = self.command(name, '--version', check=True)
            self.assertRegex(result.stdout, r'\b2\.14\b')

    def test_five_minute_display_across_saves(self):
        # vnStat keys traffic by interval start. Control the report clock independently
        # of the last database save and leave longer periods available throughout.
        start = 1735732800  # 2025-01-01 12:00:00 UTC
        self.set_usage(123456)
        with sqlite3.connect(self.db) as db:
            for table in ('hour', 'day', 'month', 'year'):
                db.execute(f"UPDATE {table} SET date=datetime(?, 'unixepoch')", (start,))

        def check(now, saved, bucket, expected, *, stale=False, zero=False, zone='UTC'):
            with self.subTest(now=now, saved=saved, bucket=bucket, zero=zero):
                with sqlite3.connect(self.db) as db:
                    db.execute("UPDATE interface SET updated=datetime(?, 'unixepoch')", (start + saved,))
                    db.execute("DELETE FROM fiveminute")
                    if bucket is not None:
                        db.execute("INSERT INTO fiveminute(interface,date,rx,tx) VALUES(1,datetime(?, 'unixepoch'),?,?)",
                                   (start + bucket, 0 if zero else 12000, 0 if zero else 4000))
                result = subprocess.run([str(PHP), str(ROOT / 'tests/fixtures/native_reports.php'),
                                         str(self.root), str(self.config), str(self.root), str(start + now)],
                                        env={**os.environ, 'TZ': zone}, text=True, capture_output=True,
                                        check=True, timeout=10)
                self.assertEqual(result.stderr, '')
                data = json.loads(result.stdout)
                widget = data['widget']
                self.assertEqual(widget['collectedAt'], start + saved)
                self.assertIs(widget['sampleStale'], stale)
                self.assertEqual(widget['response'].split(';'), expected + ['123.46 KB'] * 8)
                self.assertIn(f"</i> {expected[0]} <i class='fa fa-arrow-up'></i> {expected[1]}", data['footer'])
                self.assertIn(f"<td>{expected[0]}</td><td>{expected[1]}</td>", data['overview'])

        self.config.write_text(self.config.read_text() + 'SaveInterval 1\nUpdateInterval 20\n')
        traffic, missing = ['12.00 KB', '4.00 KB'], ['—', '—']
        check(0, 0, -300, traffic)
        for now in (149, 150, 180, 299):
            check(now, now - now % 60, 0, traffic)
        check(300, 300, 0, traffic)
        check(379, 300, 0, traffic)
        check(380, 300, 0, missing)
        check(360, 360, 300, ['0 B', '0 B'], zero=True)
        check(360, 360, None, missing)
        check(360, 360, -300, missing)
        check(360, 360, 600, missing)
        check(360, 180, 0, traffic, stale=True)
        check(450, 420, 300, traffic)
        self.config.write_text(self.config.read_text().replace('SaveInterval 1', 'SaveInterval 2'))
        check(439, 300, 0, traffic)
        check(440, 300, 0, missing)
        # UTC database on a host whose local clock differs from the stored labels.
        self.config.write_text(self.config.read_text() + 'UseUTC 1\n')
        check(299, 240, 0, traffic, zone='EST5')
        check(300, 300, 0, traffic, zone='EST5')

    def test_old_samples_and_previous_buckets_pause_thresholds(self):
        self.set_usage(2048)
        self.assertEqual(self.evaluate(), 'exceeded')
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE interface SET updated='2020-01-01 09:30:00'")
            db.execute("UPDATE hour SET date='2020-01-01 09:00:00'")
        self.assertEqual(self.evaluate(), 'unavailable')
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE interface SET updated=datetime('now','localtime')")
        self.assertEqual(self.evaluate(), 'unavailable')
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE hour SET date=datetime('now','localtime')")
        self.assertEqual(self.evaluate(), 'exceeded')

    def storage_runner(self):
        flash = self.root / 'flash'
        flash.mkdir()
        with sqlite3.connect(self.db) as db:
            db.execute('PRAGMA journal_mode=wal').fetchone()
        db.close()
        content = self.db.read_bytes()
        script = (ROOT / 'source/etc/rc.d/rc.vnstat').read_text()
        functions = script[script.index('backup_db() {'):script.index('remove_database() {')]
        functions = functions.replace('/var/run/dvm', str(self.root / 'status'))
        # Supply the same SQLite integrity query through the standard-library
        # driver so the fixture works where the SQLite CLI is not installed.
        sql = self.root / 'quick-check.py'
        sql.write_text("import sqlite3, sys\nwith sqlite3.connect('file:' + sys.argv[1] + '?mode=ro', uri=True) as db:\n"
                       "    for row in db.execute(sys.argv[2]): print(row[0])\n")
        prefix = f'''
BACKUPDB=enable
PLGPATH='{flash}'
DATABASEDIR='{self.db.parent}'
DATABASEFILE='{self.db}'
CONFIGFILE='{self.config}'
load_paths() {{ :; }}
chown() {{ :; }}
vnstat() {{ '{self.root / 'vnstat'}' "$@"; }}
sqlite3() {{ '{sys.executable}' '{sql}' "$4" "$5"; }}
'''
        def run(action):
            return subprocess.run(['bash'], input=prefix + functions + '\n' + action + '\n',
                                  text=True, capture_output=True, timeout=15)
        return run, flash, content

    def test_unusable_backups_cannot_replace_or_restore_over_valid_history(self):
        run, flash, content = self.storage_runner()
        self.assertEqual(run('backup_db').returncode, 0)
        self.assertEqual(run('backup_db').returncode, 0)
        self.assertCountEqual([path.name for path in flash.iterdir()],
                              ['vnstat.db', 'vnstat.db.path', 'vnstat.previous.tar'])
        self.assertEqual(run('health_check').stdout.splitlines(),
                         ['database=verified', 'current=verified', 'previous=verified'])
        self.assertEqual(self.db.read_bytes(), content)
        backup = flash / 'vnstat.db'
        broken = b'not a database'
        self.db.write_bytes(broken)
        self.assertNotEqual(run('backup_db').returncode, 0)
        self.assertEqual(backup.read_bytes(), content)
        backup.write_bytes(broken)
        self.assertEqual(run('health_check').stdout.splitlines(),
                         ['database=failed', 'current=failed', 'previous=verified'])
        self.assertEqual(backup.read_bytes(), broken)
        (flash / 'vnstat.db.path').write_text(f'{self.db}\n{hashlib.sha256(broken).hexdigest()}\n')
        self.db.unlink()
        # A read-only WAL health check can leave a zero-byte WAL and shared
        # memory. Preserve even those orphans until the operator isolates them.
        orphans = list(self.db.parent.glob('vnstat.db-*'))
        if orphans:
            self.assertNotEqual(run('restore_db').returncode, 0)
            self.assertFalse(self.db.exists())
            for orphan in orphans:
                orphan.rename(self.root / orphan.name)
        self.assertEqual(run('restore_db').returncode, 0)
        self.assertEqual(self.db.read_bytes(), content)
        self.assertEqual((self.root / 'status/restore-status').read_text().strip(), 'previous')
        self.db.unlink()
        (flash / 'vnstat.previous.tar').unlink()
        self.assertNotEqual(run('restore_db').returncode, 0)
        self.assertFalse(self.db.exists())
        self.assertEqual((self.root / 'status/restore-status').read_text().strip(), 'failed')

    def test_schema_loss_never_replaces_backups(self):
        run, flash, _ = self.storage_runner()
        for _ in range(2):
            self.assertEqual(run('backup_db').returncode, 0)
        before = {p.name:p.read_bytes() for p in flash.iterdir()}
        for table in ['day', 'hour', 'fiveminute', 'month', 'year', 'top']:
            with self.subTest(table=table):
                with sqlite3.connect(self.db) as db:
                    db.execute(f'ALTER TABLE {table} RENAME TO missing')
                db.close()
                try:
                    self.assertNotEqual(run('backup_db').returncode, 0)
                    self.assertNotEqual(run('backup_db').returncode, 0)
                    self.assertIn('database=failed', run('health_check').stdout)
                    self.assertEqual(before, {p.name:p.read_bytes() for p in flash.iterdir()})
                finally:
                    with sqlite3.connect(self.db) as db:
                        db.execute(f'ALTER TABLE missing RENAME TO {table}')
                    db.close()

    def test_unsafe_flash_destinations(self):
        run, flash, _ = self.storage_runner()
        for name in ['vnstat.db','vnstat.db.path','vnstat.previous.tar','vnstat.db-wal','vnstat.db-shm','vnstat.db-journal']:
            with self.subTest(name=name):
                destination = flash/name
                if name.startswith('vnstat.db-'):
                    destination.write_bytes(b'orphan')
                else:
                    destination.mkdir()
                try:
                    self.assertNotEqual(run('backup_db').returncode, 0)
                    self.assertEqual(list(flash.iterdir()), [destination])
                    if destination.is_dir(): self.assertFalse(list(destination.iterdir()))
                    else: self.assertEqual(destination.read_bytes(), b'orphan')
                finally:
                    if destination.is_dir():
                        for child in destination.iterdir(): child.unlink()
                        destination.rmdir()
                    else: destination.unlink()

    def test_interrupted_transaction_and_orphaned_journals(self):
        run, flash, _ = self.storage_runner()
        with sqlite3.connect(self.db) as db:
            self.assertEqual(db.execute("pragma journal_mode=delete").fetchone()[0], "delete")
            db.execute("create table filler(payload blob)")
            db.executemany("insert into filler values(randomblob(?))", [(3000,)] * 50)
        db.close()
        self.assertEqual(run('backup_db').returncode, 0)
        self.assertEqual(run('backup_db').returncode, 0)
        saved = {p.name: p.read_bytes() for p in flash.iterdir()}
        wal = Path(str(self.db) + '-wal')
        wal.write_bytes(b'uncheckpointed')
        self.assertNotEqual(run('backup_db').returncode, 0)
        self.assertEqual(saved, {p.name: p.read_bytes() for p in flash.iterdir()})
        wal.unlink()
        self.set_usage(123456)
        subprocess.run([sys.executable, '-c', """
import os, sqlite3, sys
db = sqlite3.connect(sys.argv[1])
db.execute("pragma cache_size=2")
db.execute("begin immediate")
db.execute("update interface set rxtotal=987654")
db.execute("update filler set payload=randomblob(3000)")
os._exit(0)
""", str(self.db)], check=True)
        journal = Path(str(self.db) + '-journal')
        self.assertGreater(journal.stat().st_size, 0)
        with self.subTest(operation='backup'):
            self.assertNotEqual(run('backup_db').returncode, 0)
            self.assertEqual(saved, {p.name: p.read_bytes() for p in flash.iterdir()})
        self.db.unlink()
        for suffix in ('-journal', '-wal', '-shm'):
            companion = Path(str(self.db) + suffix)
            if companion != journal:
                companion.write_bytes(b'orphan')
            original = companion.read_bytes()
            with self.subTest(operation='restore', suffix=suffix):
                self.assertNotEqual(run('restore_db').returncode, 0)
                self.assertFalse(self.db.exists())
                self.assertEqual(companion.read_bytes(), original)
                self.assertEqual((self.root / 'status/restore-status').read_text().strip(), 'failed')
            companion.unlink()
            self.db.unlink(missing_ok=True)
        self.assertEqual(run('restore_db').returncode, 0)
        self.assertEqual(self.db.read_bytes(), saved['vnstat.db'])

    def test_purge_revalidates_preview_and_reports_partial_results(self):
        plugin = ROOT / 'source/usr/local/emhttp/plugins/dvm'
        config = self.root / 'dvm.cfg'
        config.write_text((plugin / 'default.cfg').read_text().replace('PRIMARY="eth0"', 'PRIMARY="lo"')
                          .replace('CUSTOM1INTERFACE="noiface"', 'CUSTOM1INTERFACE="protected0"'))
        for name in ['old0', 'protected0', 'failed0']:
            self.command('vnstat', '--add', '--force', '-i', name, check=True)
        network = self.root / 'net'
        network.mkdir()
        (network / 'lo').touch()
        includes = self.root / 'include'
        includes.mkdir()
        scripts = self.root / 'scripts'
        scripts.mkdir()
        for name in ['dvm_purge.php', 'dvm_config_guard.php', 'dvm_samples.php']:
            code = (plugin / 'include' / name).read_text()
            for original, replacement in [
                ('/boot/config/plugins/dvm/dvm.cfg', config), ('/etc/vnstat/vnstat.conf', self.config),
                ('/sys/class/net', network), ('/var/lock/dvm-database.lock', self.root / 'db.lock'),
                ('/usr/bin/vnstat', self.root / 'vnstat'),
            ]:
                code = code.replace(original, str(replacement))
            (includes / name).write_text(code)
        clean = scripts / 'clean_db'
        clean.write_text((plugin / 'scripts/clean_db').read_text())
        (self.root / 'bin').mkdir()
        wrapper = self.root / 'bin/vnstat'
        wrapper.write_text(f'''#!/bin/bash
if [[ "$*" == *"--remove --force -i failed0" ]]; then exit 1; fi
exec '{self.root / 'vnstat'}' "$@"
''')
        wrapper.chmod(0o755)
        env = os.environ | {'PATH': str(wrapper.parent) + ':' + os.environ['PATH']}

        def preview():
            code = f'require {json.dumps(str(includes / "dvm_purge.php"))}; echo json_encode(dvm_purge_preview());'
            return json.loads(subprocess.check_output([str(PHP), '-r', code], env=env, text=True, stderr=subprocess.PIPE, timeout=10))

        def apply(token):
            return subprocess.run([str(PHP), str(clean), token], env=env, text=True, capture_output=True, timeout=10)

        saved = config.read_text()
        config.write_text('')
        with self.assertRaises(subprocess.CalledProcessError):
            preview()
        config.write_text(saved)
        plan = preview()
        self.assertEqual(plan['interfaces'], ['failed0', 'old0'])
        (network / 'old0').touch()
        self.assertNotEqual(apply(plan['token']).returncode, 0)
        self.assertIn('old0', self.command('vnstat', '--dbiflist', '1', check=True).stdout.splitlines())
        (network / 'old0').unlink()
        result = apply(preview()['token'])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('old0: removed.', result.stdout)
        self.assertIn('failed0: retained.', result.stdout)
        self.assertEqual(sorted(self.command('vnstat', '--dbiflist', '1', check=True).stdout.splitlines()),
                         ['failed0', 'lo', 'protected0'])

    def test_reserved_alias_characters_produce_valid_json_and_xml(self):
        alias = '<traffic>&"quoted"\\name'
        with sqlite3.connect(self.db) as db:
            db.execute('UPDATE interface SET alias=?', (alias,))
        data = json.loads(self.command('vnstat', '--json', '-i', 'lo', check=True).stdout)
        self.assertEqual(data['interfaces'][0]['alias'], alias)
        xml = ET.fromstring(self.command('vnstat', '--xml', '-i', 'lo', check=True).stdout)
        self.assertEqual(xml.findtext('interface/alias'), alias)

    def test_all_plugin_image_modes_generate_png_files(self):
        self.set_usage(1000)
        with sqlite3.connect(self.db) as db:
            db.execute("INSERT INTO fiveminute(interface,date,rx,tx) VALUES(1,datetime('now'),1000,1000)")
        for mode in ('s', '5', 'h', 'd', 'm', 'y'):
            with self.subTest(mode=mode):
                output = self.root / (mode + '.png')
                self.command('vnstati', '-' + mode, '-c', '1', '-o', str(output), '-i', 'lo', check=True)
                self.assertEqual(output.read_bytes()[:8], b'\x89PNG\r\n\x1a\n')

    def test_real_backend_through_all_php_report_modes(self):
        self.set_usage(1000)
        with sqlite3.connect(self.db) as db:
            db.execute("INSERT INTO fiveminute(interface,date,rx,tx) VALUES(1,datetime('now'),1000,1000)")
            db.execute("UPDATE interface SET created=datetime('now','localtime','-2 days'), updated=datetime('now','localtime')")
        images = self.root / 'images'
        images.mkdir()
        result = subprocess.run([str(PHP), str(ROOT / 'tests/fixtures/native_reports.php'),
                                 str(self.root), str(self.config), str(images)],
                                text=True, capture_output=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        self.assertEqual(result.stderr, '')
        results = json.loads(result.stdout)
        for format, modes in results.items():
            self.assertEqual(modes['widget']['response'], modes['dashboard']['response'])
            self.assertIn('lo', modes['widget']['interfaces'])
            self.assertIn('collectedAt', modes['widget'])
            for mode, record in modes.items():
                with self.subTest(format=format, mode=mode):
                    self.assertTrue(record['available'])
                    self.assertTrue(record['response'])
                    self.assertNotIn('dvm-threshold-error', record['response'])
                    if mode != 'report':
                        self.assertIn('red-text', record['response'])
                    if mode == 'dashboard':
                        self.assertEqual(len(record['response'].split(';')), 10)
        self.assertEqual(len(list(images.glob('*.png'))), 6)
        self.assertTrue(all(path.read_bytes().startswith(b'\x89PNG\r\n\x1a\n') for path in images.iterdir()))

        # A second collection inside vnstati's old one-minute cache window.
        previous = next(images.glob('*_h.png')).read_bytes()
        with sqlite3.connect(self.db) as db:
            db.execute('UPDATE hour SET rx=1234567890')
        again = subprocess.run(result.args, text=True, capture_output=True, timeout=20, check=True)
        self.assertEqual(again.stderr, '')
        self.assertNotEqual(previous, next(images.glob('*_h.png')).read_bytes())
        self.assertNotEqual(results['images']['report']['response'], json.loads(again.stdout)['images']['report']['response'])

    def test_212_database_history_survives_upgrade(self):
        old = self.root / 'old'
        old.mkdir()
        with tarfile.open(ROOT / 'packages/vnstat-2.12-x86_64-1_slack14.2.txz') as archive:
            for name, directory in [('vnstat', 'bin'), ('vnstatd', 'sbin')]:
                path = old / name
                path.write_bytes(archive.extractfile(f'usr/{directory}/{name}').read())
                path.chmod(0o755)
        old_db = old / 'db'
        old_db.mkdir()
        config = old / 'vnstat.conf'
        config.write_text(f'DatabaseDir "{old_db}"\nPidFile "{old}/pid"\nUseLogging 0\n')
        for name, args in [('vnstatd', ['--noadd', '--initdb']), ('vnstat', ['--add', '-i', 'lo'])]:
            subprocess.run([str(old / name), '--config', str(config), *args], check=True, capture_output=True)
        with sqlite3.connect(old_db / 'vnstat.db') as db:
            for period in ('fiveminute', 'hour', 'day', 'month', 'year'):
                db.execute(f"INSERT INTO {period}(interface,date,rx,tx) VALUES(1,'2026-01-01 00:00:00',1234,5678)")
            db.execute('UPDATE interface SET rxtotal=1234,txtotal=5678,alias=?', ('Saved history',))
            before = [line for line in db.iterdump() if "'vnstatversion'" not in line]
        for name, args in [('vnstatd', ['--noadd', '--initdb']), ('vnstat', ['--json', '-i', 'lo'])]:
            result = subprocess.run([str(self.root / name), '--config', str(config), *args], text=True, capture_output=True)
            self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        data = json.loads(result.stdout)
        self.assertEqual(data['interfaces'][0]['traffic']['total'], {'rx':1234, 'tx':5678})
        with sqlite3.connect(old_db / 'vnstat.db') as db:
            self.assertEqual([line for line in db.iterdump() if "'vnstatversion'" not in line], before)
            self.assertEqual(db.execute("SELECT value FROM info WHERE name='vnstatversion'").fetchone()[0], '2.14')
            self.assertEqual(db.execute('PRAGMA integrity_check').fetchone()[0], 'ok')

    def test_shipped_configuration_preserves_dvm_defaults(self):
        shipped = ROOT / 'source/usr/local/emhttp/plugins/dvm/vnstat/vnstat.conf'
        result = subprocess.run([str(self.root / 'vnstat'), '--config', str(shipped), '--showconfig'],
                                text=True, capture_output=True, check=True)
        for key, value in [('UpdateInterval', 20), ('PollInterval', 5), ('SaveInterval', 1),
                           ('OfflineSaveInterval', 10), ('RescanDatabaseOnSave', 1), ('AlwaysAddNewInterfaces', 1)]:
            self.assertRegex(result.stdout, rf'(?m)^;?{key}\s+{value}\s*$')

    def test_native_units_periods_directions_and_boundaries(self):
        legacy = self.root / 'vnstat-212'
        with tarfile.open(ROOT / 'packages/vnstat-2.12-x86_64-1_slack14.2.txz') as archive:
            legacy.write_bytes(archive.extractfile('usr/bin/vnstat').read())
        legacy.chmod(0o755)
        for unit_mode, factor in ((0, 1024), (1, 1000), (2, 1000)):
            self.write_config(unit_mode)
            for usage in (factor - 1, factor, factor + 1):
                self.set_usage(usage)
                for period in ("h", "d", "m", "y"):
                    for mode in ("rx", "tx"):
                        with self.subTest(unit_mode=unit_mode, usage=usage, period=period, mode=mode):
                            old = self.command("vnstat", "--alert", "0", "3", period, mode, "1", "KB", "-i", "lo")
                            self.assertIn(old.returncode, (0, 1), old.stderr)
                            self.assertEqual(old.stdout, "", "Valid native threshold unexpectedly emitted an error")
                            expected = "exceeded" if old.returncode else "normal"
                            self.assertEqual(self.evaluate(period, mode), expected)
                            prior = subprocess.run([str(legacy), '--config', str(self.config), '--alert', '0', '3',
                                                    period, mode, '1', 'KB', '-i', 'lo'], text=True, capture_output=True)
                            self.assertEqual(prior.returncode, old.returncode, prior.stderr + prior.stdout)

    def test_unit_maxima_match_native_parser(self):
        self.set_usage(1)
        for mode in (0, 1, 2):
            self.write_config(mode)
            for power, units in enumerate([['B'], ['KB','KiB','kB'], ['MB','MiB'], ['GB','GiB'],
                                           ['TB','TiB'], ['PB','PiB'], ['EB','EiB']]):
                for unit in units:
                    with self.subTest(unit=unit, mode=mode):
                        factor = 1000 if unit == 'kB' else 1024**power
                        maximum = (2**64-1) // factor
                        raw = self.command('vnstat','--json','--alert','1','0','h','rx',str(maximum),unit,'-i','lo')
                        limit = json.loads(raw.stdout)['interfaces'][0]['alert']['limit']
                        self.assertEqual(limit['limit_bytes'], maximum * factor)
                        self.assertEqual(self.evaluate(limit=str(maximum),unit=unit),'normal')
                        self.assertEqual(self.evaluate(limit=str(maximum+1),unit=unit),'error')

    def test_missing_period_data_is_error_even_with_zero_backend_status(self):
        with sqlite3.connect(self.db) as db:
            db.execute("DELETE FROM hour")
        raw = self.command("vnstat", "--json", "--alert", "1", "0", "h", "rx", "1", "KB", "-i", "lo")
        self.assertEqual(raw.returncode, 0)
        self.assertIn("Error:", raw.stdout)
        self.assertEqual(self.evaluate(), "error")

    def test_invalid_missing_and_overflow_inputs_are_errors(self):
        self.set_usage(2000)
        self.assertEqual(self.evaluate(limit="-2"), "error")
        self.assertEqual(self.evaluate(iface="missing"), "error")
        self.assertEqual(self.evaluate(limit="18446744073709551615", unit="GB"), "error")

    def test_disabled_and_leading_zero_inputs(self):
        self.set_usage(2000)
        self.assertEqual(self.evaluate(limit="-1"), "disabled")
        self.assertEqual(self.evaluate(limit="0001"), "exceeded")

    def test_effective_paths_from_native_showconfig(self):
        helper = ROOT / "source/usr/local/emhttp/plugins/dvm/include/dvm_config_guard.php"
        runner = self.root / "paths.php"
        runner.write_text("<?php\nrequire " + json.dumps(str(helper)) + ";\n" + r'''
$reader = function ($path) use ($argv) {
    exec(escapeshellarg($argv[1]).' --config '.escapeshellarg($path).' --showconfig 2>/dev/null', $lines, $status);
    if ($status !== 0) throw new RuntimeException('Native configuration query failed');
    return implode("\n", $lines);
};
echo json_encode(dvm_config_effective_paths($argv[2], $reader));
''')
        cases = [
            ('UseLogging 0\n', '/var/lib/vnstat/', '/var/run/vnstat/vnstat.pid'),
            (f'DatabaseDir "{self.root}/custom data"\nPidFile "{self.root}/custom pid"\nUseLogging 0\n',
             f'{self.root}/custom data/', f'{self.root}/custom pid'),
        ]
        for contents, database, pid in cases:
            with self.subTest(database=database):
                self.config.write_text(contents)
                result = subprocess.run([str(PHP), str(runner), str(self.root / "vnstat"), str(self.config)],
                                        text=True, capture_output=True, check=True, timeout=10)
                self.assertEqual(json.loads(result.stdout), {'DatabaseDir': database, 'PidFile': pid})


if __name__ == "__main__":
    unittest.main()
