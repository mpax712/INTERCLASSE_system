#!/usr/bin/env python3
"""Prepare, validate, replace and restore the PostgreSQL demo database."""
import argparse
import copy
import datetime
import getpass
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile
import urllib.parse
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parent.parent
WORKER = ROOT / 'scripts/demo_database.php'


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def run(args, *, env=None, data=None):
    result = subprocess.run([str(x) for x in args], cwd=ROOT, env=env, input=data,
                            text=True, capture_output=True)
    if result.returncode:
        # Commands never contain a database URL or a password.
        raise RuntimeError(f'{Path(args[0]).name} failed: {result.stderr.strip()}')
    return result.stdout


def private_json(path, value):
    path = Path(path)
    with path.open('x', encoding='utf-8') as out:
        os.chmod(path, 0o600)
        json.dump(value, out, ensure_ascii=False, indent=2)


def worker(url, command, *args, data=None):
    env = os.environ.copy()
    env['DATABASE_URL'] = url
    # No local PHP override may silently redirect an operation to another database.
    require(not (ROOT / 'includes/config.local.php').exists(),
            'Remova temporariamente a configuração local; o utilitário usa somente DATABASE_URL.')
    result = run(['php', WORKER, command, *args], env=env,
                 data=json.dumps(data, ensure_ascii=False) if data is not None else None)
    return json.loads(result)


def pg_environment(url):
    parsed = urllib.parse.urlparse(url)
    require(parsed.scheme in ('postgres', 'postgresql') and parsed.hostname, 'DATABASE_URL inválida.')
    env = os.environ.copy()
    env.update(PGHOST=parsed.hostname, PGPORT=str(parsed.port or 5432),
               PGDATABASE=urllib.parse.unquote(parsed.path.lstrip('/')),
               PGUSER=urllib.parse.unquote(parsed.username or ''),
               PGPASSWORD=urllib.parse.unquote(parsed.password or ''), PGCONNECT_TIMEOUT='15',
               PGSSLMODE=urllib.parse.parse_qs(parsed.query).get('sslmode', ['require'])[0])
    return env


def pg_bin(name):
    configured = os.environ.get('PG_BIN')
    path = Path(configured) / name if configured else shutil.which(name)
    require(path and Path(path).is_file(), f'Instale PostgreSQL 17 e defina PG_BIN; falta {name}.')
    return str(path)


def dump(url, path, schema_only=False):
    require(not Path(path).exists(), 'Backup já existe; não será sobrescrito.')
    run([pg_bin('pg_dump'), '--format=custom', '--schema=public', '--no-owner', '--no-acl',
         *(['--schema-only'] if schema_only else []), '--file', path], env=pg_environment(url))
    os.chmod(path, 0o600)
    run([pg_bin('pg_restore'), '--list', path])


def restore(url, path, replace=False):
    # Require an empty public schema by default, including standalone functions/views.
    count = int(run([pg_bin('psql'), '-X', '-At', '-v', 'ON_ERROR_STOP=1', '-c',
        "SELECT (SELECT COUNT(*) FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace "
        "WHERE n.nspname='public')+(SELECT COUNT(*) FROM pg_proc p JOIN pg_namespace n "
        "ON n.oid=p.pronamespace WHERE n.nspname='public')"], env=pg_environment(url)).strip())
    require(replace or count == 0, 'Destino não vazio. Use --replace apenas para substituir explicitamente.')
    run([pg_bin('pg_restore'), '--no-owner', '--no-acl', '--exit-on-error', '--single-transaction',
         '--clean', '--if-exists', '--dbname', pg_environment(url)['PGDATABASE'], path], env=pg_environment(url))


def checksum(path):
    with Path(path).open('rb') as source:
        return hashlib.file_digest(source, 'sha256').hexdigest()


class LocalPostgres:
    def __init__(self):
        self.directory = Path(tempfile.mkdtemp(prefix='interclasse-demo-pg-'))
        self.data = self.directory / 'data'
        self.user = getpass.getuser()
        self.port = 55439
        self.started = False

    def start(self):
        run([pg_bin('initdb'), '-D', self.data, '-A', 'trust', '-U', self.user,
             '--encoding=UTF8', '--no-locale'])
        run([pg_bin('pg_ctl'), '-D', self.data, '-l', self.directory / 'server.log',
             '-o', f'-h 127.0.0.1 -p {self.port} -k {self.directory} -F', '-w', 'start'])
        self.started = True

    def url(self, database):
        return f'postgresql://{urllib.parse.quote(self.user)}:local-demo@127.0.0.1:{self.port}/{database}?sslmode=disable'

    def create(self, name):
        require(name.startswith('interclasse_demo_'), 'Nome de banco de teste inválido.')
        run([pg_bin('createdb'), name], env=pg_environment(self.url('postgres')))
        return self.url(name)

    def stop(self):
        if self.started:
            run([pg_bin('pg_ctl'), '-D', self.data, '-m', 'fast', '-w', 'stop'])
            self.started = False


def probe_inserts(url):
    # This runs only in a disposable restoration, never on the connected source.
    parsed = urllib.parse.urlparse(url)
    require(parsed.hostname == '127.0.0.1' and parsed.path.startswith('/interclasse_demo_'), 'Probe exige cópia local.')
    run([pg_bin('psql'), '-X', '-v', 'ON_ERROR_STOP=1', '-c',
         "BEGIN; INSERT INTO classes(name) VALUES('PROBE TEMPORARIO'); "
         "INSERT INTO users(name,email,password_hash,role) VALUES('Probe','probe@demo.invalid','probe','admin'); "
         "INSERT INTO events(name,created_by,start_date) VALUES('Probe',(SELECT MAX(id) FROM users),CURRENT_DATE); ROLLBACK;"],
        env=pg_environment(url))


def safety_checks(url, model, model_data):
    before = worker(url, 'snapshot')
    try:
        restore(url, model)
    except RuntimeError as error:
        require('Destino não vazio' in str(error), 'Falha inesperada ao testar destino preenchido.')
    else:
        raise RuntimeError('Restauração aceitou destino preenchido sem --replace.')
    stale = copy.deepcopy(before)
    stale['tables']['users']['sha256'] = 'stale'
    try:
        worker(url, 'replace', data={'expected': stale, 'model': model_data})
    except RuntimeError as error:
        require('mudou desde o backup' in str(error), 'Falha inesperada ao testar concorrência.')
    else:
        raise RuntimeError('Pré-condição concorrente não foi respeitada.')
    corrupt = copy.deepcopy(model_data)
    corrupt['data']['users'][0]['class_id'] = 999999
    try:
        worker(url, 'replace', data={'expected': before, 'model': corrupt})
    except RuntimeError as error:
        require('foreign key' in str(error).lower(), 'Falha inesperada ao testar rollback.')
    else:
        raise RuntimeError('Modelo com FK inválida foi aceito.')
    require(worker(url, 'snapshot') == before, 'Rollback não preservou os registros originais.')
    result = worker(url, 'replace', data={'expected': before, 'model': model_data})
    require(result['committed'] and worker(url, 'snapshot') == before, 'Importação integral não preservou o modelo.')


def interface_invariant(before, after):
    # Existing standings pages recalculate points on GET and refresh updated_at.
    # All values, IDs, counts and every other table must remain identical.
    for snapshot in (before, after):
        for row in snapshot['data']['class_standings']:
            row.pop('updated_at', None)
        snapshot.pop('tables')
    require(before == after, 'A interface alterou dados além do timestamp da classificação.')


def browser_check(url, credentials_file, output):
    env = os.environ.copy()
    env.update(DATABASE_URL=url, APP_SESSION_DRIVER='files', APP_AUTO_SCHEMA_UPDATES='false',
               APP_DEBUG='true', APP_BASE_URL='', APP_SECURE_COOKIES='false',
               BASE_URL='http://127.0.0.1:18089/', DEMO_CREDENTIALS_FILE=str(credentials_file),
               DEMO_BROWSER_REPORT=str(output))
    log = tempfile.TemporaryFile(mode='w+')
    server = subprocess.Popen(['php', '-S', '127.0.0.1:18089', '-t', str(ROOT),
                               str(ROOT / 'scripts/demo_router.php')], cwd=ROOT, env=env,
                              stdout=log, stderr=log)
    try:
        print(run(['node', ROOT / 'tests/demo_browser.cjs'], env=env), flush=True)
    finally:
        server.terminate()
        server.wait(timeout=15)
        log.seek(0)
        errors = [line for line in log if 'Fatal error' in line or '[WEB]' in line]
        log.close()
    require(not errors, 'Erro PHP na validação visual: ' + ''.join(errors)[:1500])


def prepare(args):
    source = os.environ.get('DATABASE_URL', '')
    require(source, 'Defina DATABASE_URL sem gravar a senha em arquivos.')
    stamp = datetime.datetime.now(ZoneInfo('America/Sao_Paulo')).strftime('%Y%m%d_%H%M%S') + '_' + secrets.token_hex(2)
    original = ROOT / f'backup_original_{stamp}.dump'
    model = ROOT / f'modelo_ficticio_{stamp}.dump'
    manifest_file = ROOT / f'manifesto_demo_{stamp}.json'
    credentials_file = ROOT / f'credenciais_demo_{stamp}.json'
    browser_report = ROOT / f'validacao_demo_{stamp}.json'
    local = LocalPostgres()
    try:
        # Fail before touching the source if schema drift is discovered.
        worker(source, 'snapshot')
        print('Exportando backup original...', flush=True)
        dump(source, original)
        local.start()
        original_url = local.create('interclasse_demo_original')
        restore(original_url, original)
        expected = worker(original_url, 'snapshot')
        require(worker(source, 'snapshot') == expected, 'A origem mudou durante o backup; refaça a preparação.')
        probe_inserts(original_url)
        print('Backup original restaurado e conferido.', flush=True)
        schema_dump = local.directory / 'schema.dump'
        dump(original_url, schema_dump, schema_only=True)
        build_url = local.create('interclasse_demo_build')
        restore(build_url, schema_dump)
        seeded = worker(build_url, 'seed', str(args.seed))
        checked = worker(build_url, 'verify')
        private_json(credentials_file, seeded['credentials'])
        dump(build_url, model)
        restored_url = local.create('interclasse_demo_restored')
        restore(restored_url, model)
        require(worker(restored_url, 'snapshot') == checked['snapshot'], 'Modelo restaurado diverge da base gerada.')
        worker(restored_url, 'verify')
        probe_inserts(restored_url)
        require(worker(restored_url, 'snapshot') == checked['snapshot'], 'Teste de novas inserções não foi revertido.')
        safety_checks(restored_url, model, worker(build_url, 'snapshot', '--data'))
        print('Modelo fictício restaurado e conferido. Testando a interface...', flush=True)
        before_ui = worker(restored_url, 'snapshot', '--data')
        browser_check(restored_url, credentials_file, browser_report)
        worker(restored_url, 'verify')
        interface_invariant(before_ui, worker(restored_url, 'snapshot', '--data'))
        manifest = {'version': 1, 'seed': args.seed, 'created_at': stamp,
                    'source_snapshot': expected, 'model_snapshot': checked['snapshot'],
                    'original_backup': original.name, 'original_sha256': checksum(original),
                    'model_backup': model.name, 'model_sha256': checksum(model),
                    'credentials_file': credentials_file.name, 'browser_report': browser_report.name,
                    'validated_original_restore': True, 'validated_model_restore': True,
                    'validated_ui': True, 'validated_rollback_and_stale_source': True,
                    'applied': False, 'statuses': checked['statuses'],
                    'events': checked['events']}
        private_json(manifest_file, manifest)
        print('MANIFESTO=' + str(manifest_file), flush=True)
        if args.replace_source:
            apply_manifest(manifest_file, source, model_data=worker(build_url, 'snapshot', '--data'))
    finally:
        local.stop()


def apply_manifest(manifest_file, source, model_data=None):
    require(source, 'Defina DATABASE_URL.')
    path = Path(manifest_file).resolve()
    manifest = json.loads(path.read_text())
    require(not manifest['applied'], 'Este manifesto já foi aplicado.')
    for flag in ['validated_original_restore', 'validated_model_restore', 'validated_ui']:
        require(manifest.get(flag), 'Preparação incompleta: ' + flag)
    for label in ['original', 'model']:
        require(checksum(path.parent / manifest[label + '_backup']) == manifest[label + '_sha256'], 'Checksum inválido: ' + label)
    local = None
    try:
        if model_data is None:
            local = LocalPostgres();local.start()
            url = local.create('interclasse_demo_apply')
            restore(url, path.parent / manifest['model_backup'])
            model_data = worker(url, 'snapshot', '--data')
        require({k: v for k, v in model_data.items() if k != 'data'} == manifest['model_snapshot'], 'Modelo diverge do manifesto.')
        print('Substituindo os registros em uma única transação...', flush=True)
        result = worker(source, 'replace', data={'expected': manifest['source_snapshot'], 'model': model_data})
        manifest['applied'] = result['committed']
        manifest['applied_at'] = datetime.datetime.now(ZoneInfo('America/Sao_Paulo')).isoformat()
        # Record the committed state immediately, before post-commit checks.
        path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2))
        actual = worker(source, 'verify')
        require(actual['snapshot'] == manifest['model_snapshot'], 'Verificação posterior ao commit divergiu.')
        manifest['validated_after_commit'] = True
        path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2))
        for file in (ROOT / 'storage/cache/public').glob('*.json'):
            file.unlink()
        print('APLICADO_E_VERIFICADO=' + str(path), flush=True)
        print(json.dumps({k: v['count'] for k, v in actual['snapshot']['tables'].items()}, ensure_ascii=False), flush=True)
    finally:
        if local:
            local.stop()


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    p = commands.add_parser('prepare', help='Backups, dados fictícios e testes em PostgreSQL local.')
    p.add_argument('--seed', type=int, default=20261020)
    p.add_argument('--replace-source', action='store_true', help='Após todos os testes, substituir DATABASE_URL.')
    p = commands.add_parser('apply', help='Aplicar um modelo preparado, recusando origem modificada.')
    p.add_argument('manifest');p.add_argument('--replace-source', action='store_true', required=True)
    p = commands.add_parser('restore', help='Restaurar um dump no DATABASE_URL; destino vazio por padrão.')
    p.add_argument('dump');p.add_argument('--replace', action='store_true')
    args = parser.parse_args()
    require('17.' in run([pg_bin('pg_dump'), '--version']), 'Use os utilitários PostgreSQL 17.')
    if args.command == 'prepare':
        prepare(args)
    elif args.command == 'apply':
        apply_manifest(args.manifest, os.environ.get('DATABASE_URL', ''))
    else:
        target = os.environ.get('DATABASE_URL', '')
        require(target, 'Defina DATABASE_URL.')
        if args.replace:
            filename = ROOT / ('backup_original_antes_restauracao_' + datetime.datetime.now().strftime('%Y%m%d_%H%M%S') + '_' + secrets.token_hex(2) + '.dump')
            dump(target, filename)
            print('BACKUP_ANTES_RESTAURACAO=' + str(filename), flush=True)
        restore(target, Path(args.dump).resolve(), replace=args.replace)
        print('Restauração concluída.')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        message = str(error)
        for key in ('DATABASE_URL', 'PGPASSWORD'):
            secret = os.environ.get(key)
            if secret:
                message = message.replace(secret, '[redacted]')
        print('ERRO: ' + message, file=sys.stderr)
        sys.exit(1)
