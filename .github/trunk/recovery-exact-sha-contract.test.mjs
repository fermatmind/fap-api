import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

const recovery = readFileSync(new URL("../workflows/recovery.yml", import.meta.url), "utf8");
const deployer = readFileSync(new URL("../../deploy.php", import.meta.url), "utf8");

function taskBody(name) {
  const start = deployer.indexOf(`task('${name}'`);
  const next = deployer.indexOf("\ntask('", start + 1);

  assert.notEqual(start, -1);
  return deployer.slice(start, next === -1 ? undefined : next);
}

test("exact-SHA recovery remains usable when the active symlink is unreadable", () => {
  const caseStart = recovery.indexOf('case "$MODE" in');
  const exactStart = recovery.indexOf("exact_sha)", caseStart);
  const exactEnd = recovery.indexOf("\n            *) exit 2", exactStart);
  const beforeExact = recovery.slice(caseStart, exactStart);
  const exact = recovery.slice(exactStart, exactEnd);

  assert.notEqual(caseStart, -1);
  assert.notEqual(exactStart, -1);
  assert.notEqual(exactEnd, -1);
  assert.doesNotMatch(recovery.slice(0, caseStart), /current\/REVISION/);
  assert.match(beforeExact, /diagnose\)[\s\S]*current\/REVISION/);
  assert.match(beforeExact, /lkg\)[\s\S]*current\/REVISION/);
  assert.doesNotMatch(exact, /current\/REVISION|active=/);
  assert.match(exact, /export EVENT_INGEST_RUNTIME_ROLLBACK_SOURCE[\s\S]*deploy:code-only production/);
  assert.match(exact, /deploy:code-only production/);
  assert.match(exact, /DEPLOY_INCIDENT_RECOVERY=true/);
  assert.match(exact, /trap cleanup_lock EXIT/);
  assert.match(recovery, /DEPLOY_LOCK_RUN_ID: \$\{\{ github\.run_id \}\}/);
  assert.match(recovery, /DEPLOY_LOCK_RUN_ATTEMPT: \$\{\{ github\.run_attempt \}\}/);
  assert.match(recovery, /TRUNK_DEPLOY_SERIALIZED: "true"/);
});

test("exact-SHA recovery only supplies the active release's frozen runtime input", (t) => {
  const script = recovery.match(/<<'REMOTE'\n([\s\S]*?)\n {10}REMOTE/)[1];
  const temporary = mkdtempSync(join(tmpdir(), "exact-recovery-"));
  t.after(() => rmSync(temporary, { recursive: true, force: true }));
  const root = realpathSync(temporary);
  const active = join(root, "releases", "active");
  const source = join(active, "backend", ".event-ingest", "lkg.json");
  mkdirSync(join(active, "backend", ".event-ingest"), { recursive: true });

  function select() {
    const result = spawnSync("bash", ["-s", "--", root], { input: script, encoding: "utf8" });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  }

  assert.equal(select(), "");
  symlinkSync(active, join(root, "current"));
  assert.equal(select(), "");
  writeFileSync(source, "private fixture");
  assert.equal(select(), source);
  rmSync(join(root, "current"));
  symlinkSync(root, join(root, "current"));
  mkdirSync(join(root, "backend", ".event-ingest"), { recursive: true });
  writeFileSync(join(root, "backend", ".event-ingest", "lkg.json"), "outside the releases tree");
  assert.equal(select(), "");
});

test("code-only recovery skips runtime authority configuration hooks", () => {
  assert.match(taskBody("crawler:configure-aggregate-runtime"), /deploySkipsAuthorityMutations\(\)/);
  assert.match(taskBody("runtime:configure-seo-intel"), /deploySkipsAuthorityMutations\(\)/);
});

test("incident recovery bypasses only the unhealthy pre-activation DNS guard", () => {
  const guard = taskBody("guard:public-dns-health");

  assert.match(guard, /DEPLOY_INCIDENT_RECOVERY/);
  assert.match(guard, /deployMode\(\) !== 'code_only'/);
  assert.match(guard, /post-activation health checks remain required/);
});

test("incident recovery bypasses only the stale pre-activation queue topology check", () => {
  const guard = taskBody("guard:queue-reload-capability");

  assert.match(guard, /DEPLOY_INCIDENT_RECOVERY/);
  assert.match(guard, /deployMode\(\) !== 'code_only'/);
  assert.match(guard, /post-activation process reload remains required/);
});
