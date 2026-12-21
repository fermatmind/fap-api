import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join, resolve} from 'node:path';
import test from 'node:test';

const root = resolve(import.meta.dirname, '../..');
function audit(scenario) {
  const cwd = mkdtempSync(join(tmpdir(), 'fm-audit-'));
  try {
    mkdirSync(join(cwd, 'scripts'));
    mkdirSync(join(cwd, 'vendor/composer'), {recursive:true});
    cpSync(join(root, 'backend/scripts/pr78_verify.sh'), join(cwd, 'scripts/pr78_verify.sh'));
    writeFileSync(join(cwd, 'scripts/pr78_audit_ignores.json'), '[]');
    const pkg = {name:'example/a', version:'1.1.0', source:{reference:'abc'}};
    writeFileSync(join(cwd, 'composer.lock'), JSON.stringify({packages:[pkg], 'packages-dev':[]}));
    const installed = scenario === 'drift' ? {...pkg, source:{reference:'old'}} : pkg;
    writeFileSync(join(cwd, 'vendor/composer/installed.json'), JSON.stringify({packages:[installed],dev:true}));
    writeFileSync(join(cwd, 'composer'), `#!/bin/sh
scope=installed
case " $* " in *" --locked "*) scope=locked;; esac
if [ "$SCENARIO" = "$scope" ]; then
  echo '{"advisories":{"example/a":[{"advisoryId":"test","severity":"high"}]}}'
  exit 1
fi
if [ "$SCENARIO" = ungrouped ]; then
  echo '{"advisories":{"example/a":{"advisoryId":"test","severity":"high"}}}'
  exit 1
fi
if [ "$SCENARIO" = malformed ]; then echo '{}'; exit 0; fi
echo '{"advisories":[]}'
if [ "$SCENARIO" = offline ]; then exit 1; fi
`, {mode:0o755});
    const run = spawnSync('bash',['scripts/pr78_verify.sh'],{cwd,encoding:'utf8',
      env:{...process.env,PATH:cwd+':'+process.env.PATH,SCENARIO:scenario,ARTIFACT_ROOT:join(cwd,'artifacts')}});
    return {status:run.status, log:run.stdout+run.stderr};
  } finally { rmSync(cwd,{recursive:true,force:true}); }
}
test('locked and installed dependency audits fail closed independently', () => {
  const clean = audit('clean');
  assert.equal(clean.status,0,clean.log);
  for (const [scenario,reason] of Object.entries({
    locked:/scope=locked .*high_or_critical=1/,installed:/INSTALLED.*high_or_critical=1/,
    drift:/drift=1/, ungrouped:/audit incomplete/, malformed:/audit incomplete/, offline:/audit incomplete/
  })) {
    const run=audit(scenario);
    assert.notEqual(run.status,0,scenario);
    assert.match(run.log,reason);
  }
});
test('CI and nightly require a reachable advisory source', () => {
  for (const name of ['ci','nightly']) {
    const yaml=readFileSync(join(root,'.github/workflows',name+'.yml'),'utf8');
    assert.match(yaml,/run: composer audit --locked --no-interaction$/m);
  }
});
