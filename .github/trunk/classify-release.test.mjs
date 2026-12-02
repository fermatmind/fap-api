import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { productionBaseline, classifyRelease } from './classify-release.mjs';

const prod = 'a'.repeat(40), before = 'b'.repeat(40), head = 'c'.repeat(40);
const run = (id, sha = prod) => ({ id, head_sha: sha, status: 'completed', conclusion: 'success', head_branch: 'main', event: 'workflow_run', run_attempt: 1 });
const job = (conclusion = 'success') => ({ name: 'Production exact-SHA activation, smoke, and LKG fallback', status: 'completed', conclusion, steps: [{ name: 'Deploy once and automatically restore LKG after committed smoke failure', conclusion }] });
const scope = (pushPaths, pendingPaths) => classifyRelease({
  pushBase: before, head, baseline: { sha: prod, runId: 7 },
  isAncestor: () => true, diffPaths: (base) => base === before ? pushPaths : pendingPaths,
});

test('tests-only correction carries the unreleased runtime and its validation scope', () => {
  const result = scope(['backend/tests/Feature/Content/ContentPackLintTest.php'], [
    'backend/app/Services/Content/ContentCompileService.php', 'backend/tests/Feature/Content/ContentPackLintTest.php',
  ]);
  assert.equal(result.deploy, true);
  assert.equal(result.flags.content_assets, true);
  assert.equal(result.tests_changed, true);
  assert.equal(result.operations.publisher_required, false);
  assert.equal(result.scope.validation_base_sha, prod);
  assert.equal(result.scope.push_base_sha, before);
  assert.equal(result.scope.production_deploy_run_id, 7);
});

test('docs-only changes after an accepted runtime release still skip deployment', () => {
  const result = scope(['docs/new.md'], ['docs/new.md', 'backend/tests/Feature/OldTest.php']);
  assert.equal(result.deploy, false);
  assert.equal(result.tests_changed, false);
  assert.deepEqual(result.paths, ['docs/new.md']);
  assert.equal(result.scope.validation_base_sha, before);
});

test('a new Career publish ignores an earlier deploy-skipped documentation change', () => {
  const page = 'backend/content_assets/career/current/careers/example/zh-CN.json';
  const result = scope([page], ['backend/docs/seo/council-operations.md']);
  assert.deepEqual(result.paths, [page]);
  assert.equal(result.scope.validation_base_sha, before);
  assert.equal(result.flags.docs_rules_tests_only, false);
  assert.equal(result.operations.publisher_required, true);
});

test('pending migrations and payments keep the union of required checks', () => {
  const result = scope(['backend/tests/Feature/FixTest.php'], [
    'backend/database/migrations/2026_09_06_000000_expand_orders.php', 'backend/app/Services/Payments/PaymentService.php',
  ]);
  assert.equal(result.flags.backward_compatible_migration, true);
  assert.equal(result.flags.payment, true);
  assert.equal(result.tests_changed, true);
});

test('push paths remain checked even when they cancel an unreleased change', () => {
  const result = scope(['backend/app/Services/Example.php'], []);
  assert.equal(result.deploy, true);
  assert.equal(result.scope.validation_base_sha, before);
});

test('withdrawing both unreleased blog inputs preserves checks without selecting publication', () => {
  const inputs = ['reviewed-blog.json', 'reviewed-blog-review.json']
    .map(name => `backend/content_assets/public_content_53/${name}`);
  const service = 'backend/app/Services/ContentPromotion/ReviewedBlogPublication.php';
  const policy = (pushed, remaining) => classifyRelease({
    pushBase: before, head, baseline: { sha: prod, runId: 7 },
    isAncestor: () => true,
    diffPaths: (base, candidate) => base === before ? pushed : candidate === before ? [...inputs, service] : remaining,
  });
  const withdrawal = policy(inputs, [service]);
  assert.equal(withdrawal.deploy, true);
  assert.equal(withdrawal.operations.public_content_53_checks, true);
  assert.equal(withdrawal.operations.public_content_53_publish, false);
  assert.equal(withdrawal.operations.public_content_53_package, null);
  assert.equal(policy(inputs, [inputs[1], service]).operations.public_content_53_package, 'reviewed-blog');
  assert.equal(policy([inputs[0]], [inputs[1], service]).operations.public_content_53_package, 'reviewed-blog');
});

test('unknown, zero, and non-forward baselines fail closed', () => {
  for (const sha of ['unknown', '0'.repeat(40), prod]) {
    assert.throws(() => classifyRelease({ pushBase: before, head, baseline: { sha }, isAncestor: () => false }), /baseline/);
  }
});

test('skip receipts and failed or rerun workflows cannot become the production baseline', async () => {
  const baseline = await productionBaseline({ candidateSha: async (run) => run.head_sha,
    listRuns: async () => [run(10, head), { ...run(9), conclusion: 'failure' }, { ...run(8), run_attempt: 2 }, run(7)],
    listJobs: async (id) => { assert.ok([10, 9, 7].includes(id)); return [job(id === 7 ? 'success' : 'skipped')]; },
  });
  assert.deepEqual(baseline, { sha: prod, runId: 7 });
});

test('successful production activation remains the baseline after an independent post-production job fails', async () => {
  const baseline = await productionBaseline({ candidateSha: async (run) => run.head_sha,
    listRuns: async () => [{ ...run(10, head), conclusion: 'failure' }, run(7)],
    listJobs: async (id) => [job(id === 10 ? 'success' : 'skipped')],
  });
  assert.deepEqual(baseline, { sha: head, runId: 10 });
});

test('failed production activation retains the older accepted baseline', async () => {
  const baseline = await productionBaseline({ candidateSha: async (run) => run.head_sha,
    listRuns: async () => [{ ...run(10, head), conclusion: 'failure' }, run(7)],
    listJobs: async (id) => [job(id === 10 ? 'failure' : 'success')],
  });
  assert.deepEqual(baseline, { sha: prod, runId: 7 });
});

test('timing-only or incomplete activation evidence is rejected', async () => {
  for (const jobs of [[], [job(), job()], [{ ...job(), steps: [{ name: 'Persist push-to-production timing receipt', conclusion: 'success' }] }]]) {
    await assert.rejects(productionBaseline({ candidateSha: async (run) => run.head_sha, listRuns: async () => [run(7)], listJobs: async () => jobs }));
  }
});

test('production baseline search continues past a full page of skipped releases', async () => {
  const pages = [];
  const baseline = await productionBaseline({ candidateSha: async (run) => run.head_sha,
    listRuns: async (page) => { pages.push(page); return page === 1 ? Array.from({ length: 100 }, (_, i) => run(1000 + i)) : [run(7)]; },
    listJobs: async (id) => [job(id === 7 ? 'success' : 'skipped')],
  });
  assert.deepEqual(pages, [1, 2]);
  assert.equal(baseline.runId, 7);
});

test('missing evidence and API failures cannot silently select deploy-skip', async () => {
  await assert.rejects(productionBaseline({ candidateSha: async (run) => run.head_sha, listRuns: async () => [], listJobs: async () => [] }), /No successful/);
  await assert.rejects(productionBaseline({ candidateSha: async (run) => run.head_sha, listRuns: async () => { throw new Error('unavailable'); } }), /unavailable/);
});

test('CI uses the release-aware scope for downstream test and migration selection', () => {
  const resolver = readFileSync(new URL('./classify-release.mjs', import.meta.url), 'utf8');
  const workflow = readFileSync(new URL('../workflows/ci.yml', import.meta.url), 'utf8');
  assert.match(resolver, /actions\/workflows\/deploy\.yml\/runs\?per_page=100&page=\$\{page\}/);
  assert.doesNotMatch(resolver, /runs\?status=success/);
  assert.match(workflow, /node \.github\/trunk\/classify-release\.mjs/);
  assert.match(workflow, /base_sha="\$\(jq -r \.scope\.validation_base_sha/);
  assert.match(workflow, /PUSH_BEFORE: \$\{\{ github\.event\.before \}\}/);
  assert.match(workflow, /if \[ "\$\{#migrations\[@\]\}" -eq 0 \]; then/);
  assert.doesNotMatch(workflow, /test "\$\{#migrations\[@\]\}" -gt 0/);
});

test('displayed workflow head does not replace accepted candidate; running operational tail preserves acceptance', async () => {
  const baseline = await productionBaseline({listRuns:async () => [{...run(10, before),status:'in_progress',conclusion:null}],
    listJobs:async () => [job()], candidateSha:async () => head});
  assert.deepEqual(baseline,{sha:head,runId:10});
});
test('missing production binding cannot invent a successful baseline', async () => {
  await assert.rejects(productionBaseline({listRuns:async () => [run(7)],listJobs:async () => [job()]}), /binding reader/);
});

test('business publication failure after core activation retains LKG baseline and all pending publishers', async () => {
  const read=[];
  const baseline=await productionBaseline({
    listRuns:async()=>[{...run(10,before),conclusion:'failure'},run(7)],
    listJobs:async id=>[{...job(),conclusion:id===10?'failure':'success',steps:[{name:'Deploy once and automatically restore LKG after committed smoke failure',conclusion:'success'},{name:'Publish exact reviewed six existing bilingual EQ public pages',conclusion:id===10?'failure':'success'},{name:'Restore LKG after business publication failure',conclusion:id===10?'success':'skipped'}]}],
    candidateSha:async r=>{read.push(r.id);return r.head_sha;},
  });
  assert.deepEqual(baseline,{sha:prod,runId:7});
  assert.deepEqual(read,[7]);
  const result=classifyRelease({pushBase:before,head,baseline,isAncestor:()=>true,
    diffPaths:base=>base===before?['backend/content_assets/eq_public/candidate/20261009-new-articles/en-publication.json']:[
      'backend/content_assets/eq_public/candidate/20261009-new-articles/assets.json',
      'backend/content_assets/eq_public/candidate/20261010-existing-pages/assets.json',
      'backend/content_assets/iq_public/entry/20261009-v1/assets.json',
      'backend/content_assets/iq_public/articles/20261015-en-parity/assets.json',
      'backend/content_assets/iq_public/topics/20261010-v1/assets.json',
    ]});
  for(const operation of ['eq_new_source_articles_publish','eq_existing_public_pages_publish','eq_new_english_articles_publish','iq_public_scale_publish','iq_public_articles_publish','iq_eq_topic_publish']) assert.equal(result.operations[operation],true,operation);
  assert.equal(result.scope.validation_base_sha,prod);
});
