import { execFileSync, execFile } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { inspectPackage, workflowSignature, packageDigest, readCandidateRows, executorPaths } from './public-content-53-package.mjs';
import { verifyOnlineCandidates, readOnlinePrestate } from './public-content-53-online-qa.mjs';

export const PUBLIC_CONTENT_53_TRANSPORT_TIMEOUT_MS = 800000;
export const TRADITIONAL_INDEX_PUBLISH_TIMEOUT_MS = 2700000;

const quote = value => `'${String(value).replaceAll("'", "'\\''")}'`;
export function buildExecution(env, backendRoot) {
  if (!['staging', 'production'].includes(env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT)
    || !/^\/[a-zA-Z0-9_./-]+$/.test(env.DEPLOY_PATH ?? '')
    || !/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/.test(env.DEPLOY_USER ?? '')
    || !/^[a-zA-Z0-9][a-zA-Z0-9.:-]*$/.test(env.DEPLOY_HOST ?? '')
    || !/^[1-9][0-9]{0,4}$/.test(env.DEPLOY_PORT ?? '') || Number(env.DEPLOY_PORT) > 65535) throw new Error('PUBLIC_CONTENT_53_TRANSPORT_IDENTITY_INVALID');
  if (!env.PUBLIC_CONTENT_53_PACKAGE_NAME) throw new Error('PUBLIC_CONTENT_53_PACKAGE_SELECTION_REQUIRED');
  const binding = { ...inspectPackage(backendRoot,env.PUBLIC_CONTENT_53_PACKAGE_NAME), environment: env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT };
  const request = {
    source_commit: env.DEPLOY_SHA, workflow_run_id: env.GITHUB_RUN_ID,
    workflow_run_attempt: Number(env.GITHUB_RUN_ATTEMPT), package_sha256: binding.package_sha256,
    executor_release_sha256: binding.executor_release_sha256, release_policy_sha256: binding.release_policy_sha256,
    workflow_signature: workflowSignature(binding, env.CONTENT_PROMOTION_AUTOMATION_KEY, env.DEPLOY_SHA, env.GITHUB_RUN_ID, Number(env.GITHUB_RUN_ATTEMPT)),
    mode: 'publish', environment: binding.environment,
  };
  const command = `sudo -n -u www-data -- php ${quote(`${env.DEPLOY_PATH}/current/backend/scripts/deploy/run_public_content_53_publish.php`)}`;
  const args = ['-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10', '-o', 'ConnectionAttempts=1', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=8', '-o', 'TCPKeepAlive=yes'];
  const identity = env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT === 'staging' ? env.DEPLOY_IDENTITY_FILE_STG : env.DEPLOY_IDENTITY_FILE_PROD;
  if (identity) args.push('-o', 'IdentitiesOnly=yes', '-i', identity);
  args.push('-p', env.DEPLOY_PORT, `${env.DEPLOY_USER}@${env.DEPLOY_HOST}`, command);
  const publishTimeoutMs = env.PUBLIC_CONTENT_53_PACKAGE_NAME === 'traditional-article-index'
    ? TRADITIONAL_INDEX_PUBLISH_TIMEOUT_MS
    : PUBLIC_CONTENT_53_TRANSPORT_TIMEOUT_MS;
  return { binding, request, args, publishTimeoutMs };
}
const transport = (execution, request) => new Promise(resolve => {
  const timeout = execution.publishTimeoutMs;
  const child = execFile('ssh', execution.args, { encoding: 'utf8', timeout, maxBuffer: 262144 },
    (error, stdout) => resolve({
      status: error ? (Number.isInteger(error.code) ? error.code : 1) : 0,
      timedOut: error?.killed === true && error.signal === 'SIGTERM',
      stdout,
    }));
  child.stdin.on('error', () => {});
  child.stdin.end(JSON.stringify(request));
});
const parseResponse = bytes => {
  try { return JSON.parse(bytes ?? ''); }
  catch {
    const error = new Error('PUBLIC_CONTENT_53_PUBLICATION_JSON_INVALID');
    const value = String(bytes ?? '').trim();
    error.response_shape = !value ? 'empty' : /^[{[]/.test(value) ? 'json_like' : 'text';
    error.response_byte_count = Math.min(Buffer.byteLength(String(bytes ?? '')), 262144);
    throw error;
  }
};
const traditionalIndexQaCodes = new Set(['IDENTITY','HTML','BROWSER','SITEMAP','STAGING_SITEMAP','TIMEOUT','BODY_OR_HOLD','PEER','PROTECTED_STATE','SEO'].map(code => 'PUBLIC_CONTENT_53_TRADITIONAL_INDEX_' + code));
const mbtiQaCodes = new Set(['IDENTITY_INVALID','TRANSPORT_FAILED','API_FAILED','BANK_INVALID','GUEST_INVALID','ATTEMPT_INVALID','RESULT_INVALID','SECTION_INVALID','PRESTATE_DRIFT','BROWSER_FAILED','DOM_INVALID','NATIVE_READBACK_FAILED','DERIVED_BODY_MISMATCH'].map(code => 'MBTI_RESULT_COPY_QA_' + code));
const nativeTraditionalCode = value => /^public_content_53_traditional_page_source_(?:identity|readiness|review|hold|html|version|path|support_contact|schema_enabled|copy_(?:title|kicker|summary|seo_title|meta_description|seo_description|content_md|headings|faq_items))_(?:about|brand|charter|careers|privacy|terms|method-boundaries|science|help-contact|foundation|policies|help-faq|help-about|help-team|help-used-and-mentioned|help-for-business-and-research|common-misconceptions|data-privacy|help-data-deletion|help-payment-refund|help-privacy-data|help-result-recovery|help-unlock-failure|item-design-notes|reliability-validity|methodology|source-review-policy)$/.test(value ?? '');
const safeNativeCode = value => /^(?:public_content_53|reviewed_blog)_[a-z0-9_]+$/.test(value ?? '') || nativeTraditionalCode(value);
const diagnosticCode = error => (/^reviewed_blog_[a-z0-9_]+$/.test(error?.message ?? '') || mbtiQaCodes.has(error?.message) || traditionalIndexQaCodes.has(error?.message) || nativeTraditionalCode(error?.message)) ? error.message : /^(?:PUBLIC_CONTENT_53_[A-Z0-9_]+(?:_(?:PAGE-[0-9]{2}|TRADITIONAL-(?:about|brand|charter|careers|privacy|terms|method-boundaries|science|help-contact|foundation|policies|help-faq|help-about|help-team|help-used-and-mentioned|help-for-business-and-research|common-misconceptions|data-privacy|help-data-deletion|help-payment-refund|help-privacy-data|help-result-recovery|help-unlock-failure|item-design-notes|reliability-validity|methodology|source-review-policy)|RIASEC-(?:RIC|IAR|SAE)-(?:zh-CN|en)|BLOG-[a-z0-9-]{1,127}-(?:zh-CN|zh-TW|en)|EN-GUIDE-(?:annual-career-review-system|big5-for-career-decisions|build-five-year-career-roadmap|build-portfolio-for-career-switch|career-growth-with-manager|career-risk-management|cross-industry-move-strategy|first-90-days-in-new-role|from-mbti-to-job-fit|how-to-choose-college-major|improve-workplace-competitiveness|interview-strategy-by-role|leader-track-vs-expert-track|networking-that-actually-works|personal-brand-for-professionals|prevent-burnout-while-growing|salary-negotiation-framework))(?:_ITEM_[0-9]{1,4})?)?|public_content_53_[a-z0-9_]+)$/.test(error?.message ?? '') ? error.message : 'PUBLIC_CONTENT_53_PUBLICATION_FAILED';
function recovered(execution, response, result) {
  return response.status === 0 && result.ok === true && result.mode === 'recover'
    && result.source_commit === execution.request.source_commit
    && result.workflow_run_id === execution.request.workflow_run_id && result.workflow_run_attempt === 1
    && result.package_sha256 === execution.binding.package_sha256
    && result.executor_release_sha256 === execution.binding.executor_release_sha256 && result.sanitized === true
    && ((result.restored === true && result.recovery_status === 'restored') || (result.restored === false && result.recovery_status === 'not_required'));
}

export async function recoveryFailure(execution, execute = request => transport(execution, request), cause) {
  let completed = false;
  let recoveryCode;
  try {
    const response = await execute({ ...execution.request, mode: 'recover' });
    const result = parseResponse(response.stdout);
    if (result.ok === false) recoveryCode = diagnosticCode({ message: result.error_code });
    completed = recovered(execution, response, result);
  } catch { /* Failed recovery keeps the release failed. */ }
  const error = new Error('PUBLIC_CONTENT_53_PUBLICATION_FAILED');
  error.receipt = { schema: 'public.content53.publish.v1', ok: false,
    source_commit: execution.request.source_commit, workflow_run_id: execution.request.workflow_run_id,
    workflow_run_attempt: 1, package_sha256: execution.binding.package_sha256,
    recovery_completed: completed, transport_started: true, error_code: diagnosticCode(cause),
    ...(!completed && recoveryCode ? { recovery_error_code: recoveryCode } : {}),
    ...(['empty','json_like','text'].includes(cause?.response_shape) && Number.isInteger(cause?.response_byte_count)
      && cause.response_byte_count >= 0 && cause.response_byte_count <= 262144
      ? { transport_response: { shape: cause.response_shape, byte_count: cause.response_byte_count } } : {}), sanitized: true };
  return error;
}
export async function publish(execution, execute = request => transport(execution, request)) {
  try {
    const response = await execute(execution.request);
    if (response.timedOut === true) throw new Error('PUBLIC_CONTENT_53_SSH_TIMEOUT');
    // A failed SSH process is not an invalid JSON protocol response. Preserve
    // only its bounded exit status; never expose command, stderr or request bytes.
    if (response.status !== 0) {
      let failure;
      try { failure = JSON.parse(response.stdout ?? ''); } catch { /* No valid remote business error. */ }
      if (failure?.ok === false && failure.sanitized === true && safeNativeCode(failure.error_code))
        throw new Error(failure.error_code);
      throw new Error('PUBLIC_CONTENT_53_SSH_EXIT_' + (Number.isInteger(response.status) && response.status >= 1 && response.status <= 255 ? response.status : 'FAILED'));
    }
    const output = parseResponse(response.stdout);
    if (output.ok === false && safeNativeCode(output.error_code)) throw new Error(output.error_code);
    if (response.status !== 0 || output.ok !== true || output.schema !== 'public.content53.publish.v1'
      || output.source_commit !== execution.request.source_commit || output.workflow_run_id !== execution.request.workflow_run_id
      || output.workflow_run_attempt !== 1 || output.package_sha256 !== execution.binding.package_sha256
      || output.published_count !== execution.binding.expected_row_count || output.sanitized !== true
      || (output.staging_initialized_count !== undefined && (!Number.isInteger(output.staging_initialized_count) || output.staging_initialized_count < 0 || output.staging_initialized_count > (execution.binding.environment === 'staging' ? 1 : 0)))
      || output.phases?.map(row => row.phase).join('|') !== 'preflight|draft-import|publish|live-qa'
      || output.phases.some(row => row.readback_count !== execution.binding.expected_row_count || !/^[a-f0-9]{64}$/.test(row.receipt_sha256))) throw new Error('PUBLIC_CONTENT_53_PUBLICATION_RESPONSE_INVALID');
    return { schema: output.schema, ok: true, source_commit: output.source_commit, workflow_run_id: output.workflow_run_id,
      workflow_run_attempt: 1, package_sha256: output.package_sha256, published_count: execution.binding.expected_row_count,
      ...(output.staging_initialized_count === undefined ? {} : {staging_initialized_count:output.staging_initialized_count}),
      phases: output.phases.map(row => ({ phase: row.phase, receipt_sha256: row.receipt_sha256, readback_count: execution.binding.expected_row_count })), sanitized: true };
  } catch (cause) {
    throw await recoveryFailure(execution, execute, cause);
  }
}
const readCommand = (program, args) => execFileSync(program, args, {
  encoding: 'utf8', timeout: 30000, maxBuffer: 262144, stdio: ['ignore', 'pipe', 'pipe'],
}).trim();

function validateStagingIndexRecoveryReceipt(receipt, execution) {
  if (execution.binding.environment !== 'staging'
    || receipt.schema !== 'public.content53.publish.v1' || receipt.ok !== false || receipt.sanitized !== true
    || receipt.source_commit !== execution.request.source_commit
    || receipt.workflow_run_id !== execution.request.workflow_run_id || receipt.workflow_run_attempt !== 1
    || receipt.package_sha256 !== execution.binding.package_sha256 || receipt.transport_started !== true
    || receipt.recovery_completed !== false || receipt.recovery_error_code !== 'public_content_53_execution_lock_failed'
    || !['PUBLIC_CONTENT_53_SSH_EXIT_255', 'PUBLIC_CONTENT_53_SSH_TIMEOUT'].includes(receipt.error_code)) {
    throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_RECEIPT_INVALID');
  }
}

export async function recoverPreviousStagingIndex(env, {
  command = readCommand, fetcher = fetch, execute = transport,
} = {}) {
  const selection = 'traditional-article-index';
  if (env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT !== 'staging' || env.PUBLIC_CONTENT_53_PACKAGE_NAME !== selection
    || env.GITHUB_RUN_ATTEMPT !== '1' || !/^[a-f0-9]{40}$/.test(env.DEPLOY_SHA ?? '')
    || command('git', ['rev-parse', 'HEAD']) !== env.DEPLOY_SHA) {
    throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_SCOPE_INVALID');
  }
  const backendRoot = fileURLToPath(new URL('../../backend', import.meta.url));
  const read = async path => {
    const response = await fetcher('https://staging-api.fermatmind.com' + path, {
      redirect: 'error', signal: AbortSignal.timeout(20000), headers: {'Cache-Control':'no-cache'},
    });
    if (!response.ok) throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_READ_FAILED');
    return response.json();
  };
  const current = async () => (await read('/revision')).revision;
  const members = async () => {
    const payload = await read('/api/v0.5/seo/sitemap-source');
    if (payload.ok !== true || payload.source !== 'backend_sitemap_generator' || !Array.isArray(payload.items))
      throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_SITEMAP_INVALID');
    return payload.items.map(item => new URL(item.loc).pathname)
      .sort();
  };
  const previous = await current();
  const currentDigest = packageDigest(backendRoot, selection);
  const candidatePaths = new Set(readCandidateRows(backendRoot, currentDigest, 'staging').candidates
    .map(row => new URL(row.traditional_article_index.target.canonical).pathname));
  if (!/^[a-f0-9]{40}$/.test(previous ?? '') || previous === env.DEPLOY_SHA) {
    throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_STATE_INVALID');
  }
  const active = await members();
  command('git', ['merge-base', '--is-ancestor', previous, env.DEPLOY_SHA]);
  const runs = JSON.parse(command('gh', ['run', 'list', '--workflow', 'deploy.yml', '--commit', previous,
    '--branch', 'main', '--event', 'workflow_run', '--status', 'failure', '--limit', '2',
    '--json', 'databaseId,headSha,attempt,status,conclusion',
  ]));
  if (runs.length === 0 && !active.some(path => candidatePaths.has(path))) return;
  if (runs.length !== 1 || runs[0].headSha !== previous || runs[0].attempt !== 1
    || runs[0].status !== 'completed' || runs[0].conclusion !== 'failure'
    || !Number.isSafeInteger(runs[0].databaseId) || runs[0].databaseId < 1) {
    throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_RUN_INVALID');
  }
  const run = String(runs[0].databaseId);
  const directory = mkdtempSync(resolve(env.RUNNER_TEMP, 'traditional-index-recovery-'));
  try {
    const artifact = 'public-content-53-staging-' + previous + '-' + run + '-1';
    command('gh', ['run', 'download', run, '--name', artifact, '--dir', directory]);
    const receipt = JSON.parse(readFileSync(resolve(directory, 'staging.json'), 'utf8'));
    const historical = resolve(directory, 'checkout');
    command('git', ['worktree', 'add', '--detach', historical, previous]);
    try {
      const historicalBackend = resolve(historical, 'backend');
      const digest = packageDigest(historicalBackend, selection);
      const priorPaths = new Set(readCandidateRows(historicalBackend, digest, 'staging').candidates
        .map(row => new URL(row.traditional_article_index.target.canonical).pathname));
      const expectedActive = active.filter(path => priorPaths.has(path));
      if (!expectedActive.length && !active.some(path => candidatePaths.has(path))) return;
      if (expectedActive.length !== priorPaths.size || await current() !== previous) {
        throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_STATE_INVALID');
      }
      const execution = buildExecution({...env, DEPLOY_SHA:previous, GITHUB_RUN_ID:run}, historicalBackend);
      validateStagingIndexRecoveryReceipt(receipt, execution);
      const response = await execute(execution, {...execution.request, mode:'recover'});
      const result = parseResponse(response.stdout);
      if (!recovered(execution, response, result) || result.restored !== true
        || await current() !== previous || (await members()).some(path => priorPaths.has(path) || candidatePaths.has(path))) {
        throw new Error('PUBLIC_CONTENT_53_PREVIOUS_STAGING_RECOVERY_FAILED');
      }
    } finally {
      command('git', ['worktree', 'remove', historical]);
    }
  } finally {
    rmSync(directory, {recursive:true, force:true});
  }
}

function failedBeforeTransport(env) {
  if (!/^[a-f0-9]{40}$/.test(env.DEPLOY_SHA ?? '') || !/^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID ?? '')
    || env.GITHUB_RUN_ATTEMPT !== '1') throw new Error('PUBLIC_CONTENT_53_WORKFLOW_IDENTITY_INVALID');
  const error = new Error('PUBLIC_CONTENT_53_PUBLICATION_FAILED');
  error.receipt = { schema: 'public.content53.publish.v1', ok: false, source_commit: env.DEPLOY_SHA,
    workflow_run_id: env.GITHUB_RUN_ID, workflow_run_attempt: 1, package_sha256: packageDigest(resolve('backend')),
    transport_started: false, recovery_completed: true, recovery_status: 'not_required', sanitized: true };
  return error;
}
async function cli() {
  const env = process.env;
  let execution = null;
  let transportStarted = false;
  const directory = resolve(env.RUNNER_TEMP, 'public-content-53-publication');
  try {
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    if (execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim() !== env.DEPLOY_SHA) throw new Error('PUBLIC_CONTENT_53_CHECKOUT_SHA_MISMATCH');
    execution = buildExecution(env, resolve('backend'));
    const prestate = await readOnlinePrestate(env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT, resolve('backend'),fetch,undefined,execution.binding.package_sha256);
    transportStarted = true;
    const receipt = await publish(execution);
    try {
      receipt.online_acceptance = await verifyOnlineCandidates(env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT, resolve('backend'), fetch, undefined, prestate,execution.binding.package_sha256);
    } catch (cause) {
      throw await recoveryFailure(execution, undefined, cause);
    }
    writeFileSync(resolve(directory, `${env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT}.json`), `${JSON.stringify(receipt)}\n`, { flag: 'wx', mode: 0o600 });
  } catch (original) {
    const error = original.receipt ? original : transportStarted ? await recoveryFailure(execution) : failedBeforeTransport(env);
    error.receipt.error_code ??= diagnosticCode(original);
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    writeFileSync(resolve(directory, `${env.PUBLIC_CONTENT_53_PUBLISH_ENVIRONMENT}.json`), `${JSON.stringify(error.receipt)}\n`, { flag: 'wx', mode: 0o600 });
    throw error;
  }
}
if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  const recovery = process.argv[2] === 'recover-previous-staging-index';
  const operation = recovery ? recoverPreviousStagingIndex(process.env) : cli();
  operation.catch(error => {
    const code = recovery && /^PUBLIC_CONTENT_53_PREVIOUS_STAGING_[A-Z_]+$/.test(error.message)
      ? error.message
      : error.receipt?.error_code ?? (recovery ? 'PUBLIC_CONTENT_53_PREVIOUS_STAGING_RECOVERY_FAILED' : 'PUBLIC_CONTENT_53_PUBLICATION_FAILED');
    process.stderr.write(`${code}\n`);
    process.exitCode = 1;
  });
}
