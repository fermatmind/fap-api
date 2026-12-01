// Deployer and Career file readback share one forward deadline. Reserve a
// separate 30m LKG rebuild, 15m bounded closeout, and both 30s kill graces.
// Other publishers remain outside the forward deadline: their allowances
// include business execution/recovery and bounded reader settlement.
// Count the verified selected package, not the historical lane name. Each
// public page reserves 600s for prestate (up to two read-only browsers),
// API/DOM parsing and the existing
// 360s cache-settlement loop (including its final bounded browser attempt).
// Both 800s publication/recovery SSH limits remain reserved separately.
import {readCandidateRows,packageDigest} from './public-content-53-package.mjs';
import {TRADITIONAL_INDEX_QA_WINDOW_MS, TRADITIONAL_CMS_INDEX_WAIT_MS, TRADITIONAL_CMS_INDEX_MAX_ROWS} from './public-content-53-online-qa.mjs';
import {PUBLIC_CONTENT_53_TRANSPORT_TIMEOUT_MS, TRADITIONAL_INDEX_PUBLISH_TIMEOUT_MS} from './public-content-53-publish.mjs';
import {IQ_PUBLICATION_TRANSPORT_TIMEOUT_MS} from './iq-public-scale-publish.mjs';
import {IQ_CANDIDATE_READ_TIMEOUT_MS, IQ_HTTP_READ_TIMEOUT_MS} from './iq-public-scale-online-qa.mjs';

// Two locales: API + HTML per locale, then a real browser and final assertion.
// Keep the shared reader unchanged. Its 45s timer can overrun by one synchronous
// 30s DOM assertion; browser shutdown takes <=6.5s, and final DOM QA another 30s.
// Source contracts bind those shared limits; 120s covers local package/setup work.
export const IQ_PUBLIC_SCALE_BUDGET_SECONDS = Math.ceil(
  (2 * IQ_PUBLICATION_TRANSPORT_TIMEOUT_MS + IQ_CANDIDATE_READ_TIMEOUT_MS
    + 4 * IQ_HTTP_READ_TIMEOUT_MS + 2 * (45000 + 30000 + 6500 + 30000)) / 1000 + 120,
);

// Match the existing online QA: 31 native rows are covered by all four
// server adapter phases; the one INTJ-T row consumes the shared real QA sample.
export function publicContentOnlineRows(rows) {
  const adapterOnly = rows.filter(row => row.kind === 'mbti-result'
    && row.page_id.endsWith('-NATIVE-LEAVES') && row.identity.slug !== 'intj-t').length;
  return rows.length - adapterOnly || undefined;
}

// Reserve both transports and two bounded QA windows. A final HTTP/DOM
// group and two representative browser reads may finish after a window.
export const TRADITIONAL_INDEX_BUDGET_SECONDS =
  (2 * TRADITIONAL_INDEX_PUBLISH_TIMEOUT_MS) / 1000
  + 2 * (TRADITIONAL_INDEX_QA_WINDOW_MS / 1000 + 60) + 160;

// The CMS index package reads API rows six at a time and checks three
// siblings for each of three families and two listings. No browser runs
// per row. Each window leaves 480s for the last HTTP/DOM batch or prestate
// transport retry, in addition to both unchanged SSH transports.
export const TRADITIONAL_CMS_INDEX_BUDGET_SECONDS =
  (2 * PUBLIC_CONTENT_53_TRANSPORT_TIMEOUT_MS) / 1000
  + 2 * (TRADITIONAL_CMS_INDEX_WAIT_MS / 1000 + 480) + 160;

export function requiredSeconds(deployMinutes, operations, publicContentRows = 53, newArticleDiscovery = false) {
  if (![30,35,60].includes(deployMinutes)) throw new Error('DEPLOY_BUDGET_INVALID');
  if (!operations || typeof operations !== 'object' || Array.isArray(operations)) throw new Error('OPERATIONS_INVALID');
  const consumers = {
    reviewed_science_pages_publish: 1500,
    career_directory_projection: 1500,
    eq_new_source_articles_publish: 2600,
    eq_existing_public_pages_publish: 6000,
    eq_new_english_articles_publish: 2600,
    iq_public_scale_publish: IQ_PUBLIC_SCALE_BUDGET_SECONDS,
    iq_public_articles_publish: 8000,
    iq_eq_topic_publish: 3000,
  };
  for (const name of [...Object.keys(consumers), 'public_content_53_publish', 'career_current_authority_release']) {
    if (operations[name] !== undefined && typeof operations[name] !== 'boolean') throw new Error('OPERATION_INVALID');
  }
  if (operations.career_current_authority_release && deployMinutes !== 60) throw new Error('CAREER_FORWARD_BUDGET_INVALID');
  if (operations.public_content_53_publish) {
    if (!Number.isSafeInteger(publicContentRows) || publicContentRows < 1) throw new Error('PUBLIC_CONTENT_ROW_COUNT_INVALID');
    if (operations.public_content_53_package === 'traditional-article-index') {
      if (publicContentRows > 115) throw Error('TRADITIONAL_INDEX_ROW_COUNT_INVALID');
      consumers.public_content_53_publish = TRADITIONAL_INDEX_BUDGET_SECONDS;
    } else if (operations.public_content_53_package === 'science-cms-index') {
      if (publicContentRows !== 6) throw Error('SCIENCE_CMS_INDEX_ROW_COUNT_INVALID');
      consumers.public_content_53_publish = TRADITIONAL_CMS_INDEX_BUDGET_SECONDS;
    } else if (operations.public_content_53_package === 'traditional-cms-index') {
      if (publicContentRows !== TRADITIONAL_CMS_INDEX_MAX_ROWS) throw Error('TRADITIONAL_CMS_INDEX_ROW_COUNT_INVALID');
      consumers.public_content_53_publish = TRADITIONAL_CMS_INDEX_BUDGET_SECONDS;
    } else {
      consumers.public_content_53_publish = 1600 + publicContentRows * 600 + (newArticleDiscovery ? 360 : 0);
    }
  }
  return deployMinutes*60 + 1800 + 900 + 60 + Object.entries(consumers)
    .reduce((sum,[name,seconds])=>sum+(operations[name] === true ? seconds : 0),0);
}

// Explicit setup policy, not an observed upper bound. Elapsed setup is still
// charged by the activation guard. All child and recovery allowances stay intact.
export const PRODUCTION_SETUP_RESERVE_SECONDS = 600;
// https://docs.github.com/en/actions/reference/limits — GitHub-hosted job limit.
export const PRODUCTION_MAX_JOB_MINUTES = 360;

export function productionJobBudget(required, publicContent = false) {
  if (!Number.isSafeInteger(required) || required <= 0 || typeof publicContent !== 'boolean') throw Error('PRODUCTION_BUDGET_INVALID');
  const minutes = Math.max(publicContent ? 190 : 120, Math.ceil((required + PRODUCTION_SETUP_RESERVE_SECONDS) / 60));
  if (minutes > PRODUCTION_MAX_JOB_MINUTES) throw Error('PRODUCTION_BUDGET_EXCEEDS_PLATFORM_LIMIT');
  return {setup_reserve_seconds:PRODUCTION_SETUP_RESERVE_SECONDS,job_timeout_minutes:minutes,job_budget_seconds:minutes*60};
}

export function productionPlan(operations, context = {}, publicContentRows, newArticleDiscovery = false) {
  if (!operations || typeof operations !== 'object' || Array.isArray(operations)) throw Error('OPERATIONS_INVALID');
  if (!context || typeof context !== 'object' || Array.isArray(context)
    || Object.entries(context).some(([key,value]) => !['careerCurrent','competitiveEvidence','councilRuntimeCloseout'].includes(key) || typeof value !== 'boolean')) throw Error('PRODUCTION_CONTEXT_INVALID');
  if (operations.career_cache !== undefined && typeof operations.career_cache !== 'boolean') throw Error('OPERATION_INVALID');
  if (operations.public_content_53_publish === true && (!Number.isSafeInteger(publicContentRows) || publicContentRows < 1)) throw Error('PUBLIC_CONTENT_ROW_COUNT_INVALID');
  const deployMinutes = context.careerCurrent || operations.career_cache === true
    || (context.competitiveEvidence && context.councilRuntimeCloseout) ? 60 : context.competitiveEvidence ? 35 : 30;
  const required = requiredSeconds(deployMinutes,operations,publicContentRows,newArticleDiscovery);
  return {deploy_minutes:deployMinutes,required_seconds:required,...productionJobBudget(required,operations.public_content_53_publish === true)};
}

if (process.argv[1] && import.meta.url === new URL(`file://${process.argv[1]}`).href) {
  const planMode = process.argv[2] === 'plan';
  const operations = JSON.parse(Buffer.from(planMode ? process.env.OPERATIONS_BASE64 : process.argv[3], 'base64').toString());
  const rows = operations.public_content_53_publish === true ? readCandidateRows('backend',packageDigest('backend',operations.public_content_53_package)).candidates : [];
  const count = publicContentOnlineRows(rows);
  if (planMode) {
    const flag = name => {
      if (!['true','false'].includes(process.env[name])) throw Error('PRODUCTION_CONTEXT_INVALID');
      return process.env[name] === 'true';
    };
    const plan = productionPlan(operations,{careerCurrent:flag('CAREER_CURRENT'),competitiveEvidence:flag('COMPETITIVE_EVIDENCE'),
      councilRuntimeCloseout:flag('COUNCIL_RUNTIME_CLOSEOUT')},count,rows.some(row=>row.new_article));
    for (const [key,value] of Object.entries(plan)) process.stdout.write(`${key}=${value}\n`);
  } else process.stdout.write(String(requiredSeconds(Number(process.argv[2]),operations,count,rows.some(row=>row.new_article)))+'\n');
}
