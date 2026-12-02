import { selectOperations } from './impact-consumers.mjs';
import { githubProductionEvidence } from './production-evidence.mjs';
import { execFileSync, spawnSync } from 'node:child_process';
import { classifyPaths } from './classify-paths.mjs';
import { packagePath } from './public-content-53-package.mjs';
import { analyzeCareerContentOnlyFromGit } from './classify-career-content-only.mjs';
import { writeFileSync } from 'node:fs';

const productionJob = 'Production exact-SHA activation, smoke, and LKG fallback';
const activationStep = 'Deploy once and automatically restore LKG after committed smoke failure';
const reviewedBlogInputs = ['reviewed-blog.json', 'reviewed-blog-review.json']
  .map(name => `backend/${packagePath}/${name}`);
const validSha = (value) => /^[a-f0-9]{40}$/.test(value ?? '') && value !== '0'.repeat(40);

export async function productionBaseline({ listRuns, listJobs, candidateSha, skipEvidence }) {
  if (typeof candidateSha !== 'function') throw new Error('Production binding reader is required');
  for (let page = 1; ; page++) {
    const runs = await listRuns(page);
    if (!Array.isArray(runs)) throw new Error('Invalid deployment run response');
    for (const run of runs) {
      if (!['completed', 'in_progress'].includes(run.status)
        || (run.status === 'completed' && !['success', 'failure'].includes(run.conclusion))
        || run.head_branch !== 'main' || run.event !== 'workflow_run' || run.run_attempt !== 1) continue;
      if (!Number.isSafeInteger(run.id)) throw new Error('Invalid deployment identity');
      const jobs = await listJobs(run.id);
      if (!Array.isArray(jobs)) throw new Error('Invalid deployment jobs response');
      const production = jobs.filter(job => job.name === productionJob);
      if (!production.length && (run.status === 'in_progress' || run.conclusion === 'failure')) continue;
      if (production.length !== 1) throw new Error('Ambiguous production job evidence');
      const job = production[0];
      if (job.conclusion === 'skipped' || (job.conclusion === 'success' && job.steps?.some(step=>step.name===activationStep && step.conclusion==='skipped'))) {
        if (skipEvidence) await skipEvidence(run,jobs);
        continue;
      }
      // Business publication and its automatic recovery are part of this job.
      // A successful core activation step cannot override its failed outcome.
      if (job.status !== 'completed' || job.conclusion === 'failure') continue;
      if (!['success','failure'].includes(job.conclusion)
        || job.steps?.filter(step => step.name === activationStep && step.conclusion === 'success').length !== 1) {
        throw new Error('Successful workflow lacks production activation evidence');
      }
      const sha = await candidateSha(run,job);
      if (!validSha(sha)) throw new Error('Invalid production candidate binding');
      return { sha, runId: run.id };
    }
    if (runs.length < 100) throw new Error('No successful production activation found');
  }
}

export function classifyRelease({ pushBase, head, baseline, diffPaths, isAncestor }) {
  if (![pushBase, head, baseline.sha].every(validSha)
    || !isAncestor(pushBase, head) || !isAncestor(baseline.sha, head)) {
    throw new Error('Indeterminate or non-forward release baseline');
  }
  const pushPaths = diffPaths(pushBase, head);
  const push = classifyPaths(pushPaths);
  const pendingPaths = diffPaths(baseline.sha, pushBase);
  const pendingRuntime = pendingPaths.length > 0 && classifyPaths(pendingPaths).deploy;
  const classification = pendingRuntime ? classifyPaths([...pushPaths, ...pendingPaths]) : push;
  // A full withdrawal cancels this unpublished batch while retaining the union of CI checks.
  if (classification.operations.public_content_53_package === 'reviewed-blog'
    && isAncestor(baseline.sha, pushBase)
    && reviewedBlogInputs.every(path => pushPaths.includes(path) && pendingPaths.includes(path))) {
    const productionChanges = new Set(diffPaths(baseline.sha, head));
    if (reviewedBlogInputs.every(path => !productionChanges.has(path))) {
      classification.operations.public_content_53_publish = false;
      classification.operations.public_content_53_package = null;
    }
  }

  return {
    ...classification,
    scope: {
      push_base_sha: pushBase,
      production_base_sha: baseline.sha,
      production_deploy_run_id: baseline.runId,
      validation_base_sha: pendingRuntime && isAncestor(baseline.sha, pushBase) ? baseline.sha : pushBase,
    },
  };
}

export function applyCareerContentOnly(classification, careerReceipt) {
  const careerContentOnly = careerReceipt.status === 'eligible'
    && careerReceipt.release_mode === 'career_content_only';
  const careerFirstPublish = careerReceipt.status === 'eligible'
    && careerReceipt.release_mode === 'career_first_publish';
  classification.operations.career_content_only = careerContentOnly;
  classification.operations.career_first_publish = careerFirstPublish;
  if (careerContentOnly && careerReceipt.invariants?.indexability_unchanged === true && careerReceipt.invariants?.discoverability === false) classification.operations.url_truth = false;
  if (careerFirstPublish || ['BODY_ELIGIBILITY_CHANGED', 'BODY_ELIGIBILITY_UNPROVEN', 'MANIFEST_IDENTITY_CHANGED'].includes(careerReceipt.reason)) {
    classification.flags.seo_discoverability = true;
    if (!classification.categories.includes('seo_discoverability')) {
      classification.categories.push('seo_discoverability');
    }
    classification.mixed = classification.categories.length > 1;
    classification.reasons.seo_discoverability.push(...classification.paths.filter(
      (path) => /^backend\/content_assets\/career\/current\/careers\//.test(path),
    ));
  }
  classification.career_content_change = structuredClone(careerReceipt);
  return classification;
}

export async function resolveProductionBaseline(repository) {
  const api = (path, query) => {
    try {
      return JSON.parse(execFileSync('gh', ['api', `repos/${repository}/${path}`, '--jq', query], {
        encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'pipe'],
      }));
    } catch {
      throw new Error('Unable to read deployment evidence from GitHub');
    }
  };
  const evidence = githubProductionEvidence(repository);
  return productionBaseline({
    candidateSha: evidence, skipEvidence: evidence.skip,
    // Read the ordered workflow history without the API status filter. The
    // resolver already verifies every terminal state and production activation
    // step locally; relying on the filtered endpoint can return a stale subset
    // and incorrectly roll the production baseline backwards.
    listRuns: (page) => api(`actions/workflows/deploy.yml/runs?per_page=100&page=${page}`, '.workflow_runs | map({id, head_sha, status, conclusion, head_branch, event, run_attempt})'),
    listJobs: evidence.jobs,
  });
}

async function cli() {
  const repository = process.env.GITHUB_REPOSITORY;
  if (!/^[\w.-]+\/[\w.-]+$/.test(repository ?? '')) throw new Error('Invalid repository');
  const baseline = await resolveProductionBaseline(repository);
  const classification = classifyRelease({
    pushBase: process.env.PUSH_BEFORE, head: process.env.GITHUB_SHA, baseline,
    isAncestor: (base, head) => spawnSync('git', ['merge-base', '--is-ancestor', base, head]).status === 0,
    diffPaths: (base, head) => execFileSync('git', ['diff', '--no-renames', '--name-only', '-z', base, head], {
      encoding: 'utf8',
    }).split('\0').filter(Boolean),
  });
  const careerReceipt = analyzeCareerContentOnlyFromGit(
    classification.scope.validation_base_sha,
    process.env.GITHUB_SHA,
    classification.paths,
  );
  Object.assign(classification.operations, selectOperations(classification.paths, process.cwd(), {base: classification.scope.validation_base_sha, head: process.env.GITHUB_SHA}));
  applyCareerContentOnly(classification, careerReceipt);
  writeFileSync('career-content-change-receipt.json', `${JSON.stringify(careerReceipt, null, 2)}\n`);
  process.stdout.write(`${JSON.stringify(classification, null, 2)}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) {
  cli().catch((error) => { process.stderr.write(`${error.message}\n`); process.exitCode = 1; });
}
