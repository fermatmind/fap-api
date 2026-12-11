import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync, existsSync } from 'node:fs';
import { isEqOnlyPromotionRegistration } from './eq-new-source-package.mjs';
import { isEqExistingOnlyPromotionRegistration, isEqExistingOnlyContextFactoryChange } from './eq-existing-public-package.mjs';
import { isIqOnlyPromotionRegistration, isIqOnlyContextFactoryChange } from './iq-public-scale-package.mjs';
import { isIqArticleOnlyPromotionRegistration, isIqArticleOnlyContextFactoryChange } from './iq-public-article-package.mjs';
import { isIqEqTopicOnlyPromotionRegistration, isIqEqTopicOnlyContextFactoryChange } from './iq-eq-topic-package.mjs';
import { isPublic53OnlyPromotionRegistration, isPublic53OnlyContextFactoryChange } from './public-content-53-package.mjs';
// Resolve actual PHP consumers through App symbols and literal configuration reads.
// Dynamic container bindings, routes, schema, bootstrap and dependency inputs are shared.
export function executionDependencyText(path, body) {
  if(path !== 'backend/app/Console/Commands/CareerPublicResolutionTypeMatrix.php')return body;
  // These literal owner_paths are returned policy metadata, never opened or
  // executed. Keep the declaring file, real imports and all unknown expressions.
  const replacements = [];
  for (const match of body.matchAll(/'owner_paths'\s*=>\s*\[/g)) {
    let cursor = match.index + match[0].length;
    const skipWhitespace = () => { while (cursor < body.length && /\s/u.test(body[cursor])) cursor++; };
    while (cursor < body.length) {
      skipWhitespace();
      if (!body.startsWith("'app/", cursor)) break;
      cursor += 5;
      const start = cursor;
      while (cursor < body.length && !["'", "\\", "\n", "\r"].includes(body[cursor])) cursor++;
      if (cursor === start || body[cursor] !== "'") break;
      cursor++;
      skipWhitespace();
      if (body[cursor] === ',') { cursor++; skipWhitespace(); }
      else if (body[cursor] !== ']') break;
      if (body[cursor] === ']') {
        const end = cursor;
        cursor++;
        skipWhitespace();
        if (cursor < body.length && ![',', ']'].includes(body[cursor])) break;
        replacements.push([match.index + match[0].length, end]);
        break;
      }
    }
  }
  let previous = 0;
  const parts = [];
  for (const [start, end] of replacements) {
    parts.push(body.slice(previous, start));
    previous = end;
  }
  parts.push(body.slice(previous));
  return parts.join('');
}
export function phpConsumers(root = process.cwd(), range = {}) {
  root=execFileSync('git',['rev-parse','--show-toplevel'],{cwd:root}).toString().trim();
  const files = execFileSync('git', ['ls-files', '-z', 'backend/app', 'backend/config', 'backend/tests'], {cwd:root}).toString().split('\0').filter(p=>p.endsWith('.php'));
  const deleted = new Set();
  if (/^[a-f0-9]{40}$/.test(range.base ?? '') && /^[a-f0-9]{40}$/.test(range.head ?? '')) {
    for (const path of execFileSync('git', ['diff', '--no-renames', '--diff-filter=D', '--name-only', '-z', range.base, range.head, '--', 'backend/app', 'backend/config'], {cwd:root}).toString().split('\0').filter(p=>p.endsWith('.php'))) {
      deleted.add(path);
      if (!files.includes(path)) files.push(path);
    }
  }
  const symbols = new Map(), sources = new Map();
  for (const path of files) {
    const present = existsSync(`${root}/${path}`);
    if (!present && !deleted.has(path)) continue;
    const body = present ? readFileSync(`${root}/${path}`, 'utf8')
      : execFileSync('git', ['show', `${range.base}:${path}`], {cwd:root, encoding:'utf8'});
    sources.set(path,body);
    const ns = /namespace\s+((?:App|Tests)\\[\w\\]+)\s*;/.exec(body)?.[1];
    const cls = /\b(?:class|interface|trait|enum)\s+(\w+)/.exec(body)?.[1];
    if (ns && cls) symbols.set(`${ns}\\${cls}`,path);
  }
  const byNamespace=new Map();
  for(const [symbol,file] of symbols){const ns=symbol.slice(0,symbol.lastIndexOf('\\')); const bucket=byNamespace.get(ns)??[];bucket.push([symbol,file]);byNamespace.set(ns,bucket);}
  const edges = new Map();
  for (const [path,body] of sources) {
    const imports = [...body.matchAll(/\b(?:App|Tests)\\[A-Za-z_][\w\\]+/g)].map(m=>symbols.get(m[0])).filter(Boolean);
    for (const group of body.matchAll(/use\s+((?:App|Tests)\\[\w\\]+)\{([^}]+)\}/g)) for(const member of group[2].split(',')) {
      const file=symbols.get(group[1]+member.trim().split(/\s+as\s+/)[0]);if(file)imports.push(file);
    }
    for(const match of executionDependencyText(path,body).matchAll(/(['"])((?:backend\/)?(?:app|config|resources|content_assets|content_packs|scripts|tests|\.github)\/[^'"\n]+)\1/g)) {
      const file=sources.has(match[2])?match[2]:'backend/'+match[2]; if(existsSync(`${root}/${file}`)) imports.push(file);
    }
    if (/\$this->(?:get|post|put|delete|patch)(?:Json)?\(/.test(body)) imports.push('backend/routes/api.php');
    const ns = /namespace\s+((?:App|Tests)\\[\w\\]+)\s*;/.exec(body)?.[1];
    for (const [symbol,file] of byNamespace.get(ns) ?? []) if (new RegExp(`\\b${symbol.split('\\').at(-1)}\\b`).test(executionDependencyText(path,body))) imports.push(file);
    for (const match of body.matchAll(/\bconfig\(\s*['"]([\w-]+)(?:\.[^'"]*)?['"]/g)) {
      const config=`backend/config/${match[1]}.php`; if(sources.has(config)) imports.push(config);
    }
    edges.set(path,[...new Set(imports)]);
  }
  const closure = roots => {
    const found = new Set(roots), pending=[...found];
    while(pending.length) for(const file of edges.get(pending.pop()) ?? []) if(!found.has(file)){found.add(file);pending.push(file);}
    return found;
  };
  const consumer = expressions => closure(files.filter(path=>expressions.some(re=>re.test(path))));
  return {files: files.filter(path=>existsSync(`${root}/${path}`)), sources, edges, closure, consumer};
}
// The reviewed data migration writes only the Article service grant and RBAC
// pivots. Keep migration validation and deployment, without republishing
// unrelated authorities. Any change to the reviewed bytes is shared again.
const articleGrantMigration = 'backend/database/migrations/2026_12_11_210000_grant_scoped_article_publication.php';
const articleGrantSha = '69faec52fd24e20d291ce4a5d52047f456f40a7c157e769e86054a50a8c0ff3f';
function isArticleGrantMigration(path, root) {
  if (path !== articleGrantMigration) return false;
  try {
    return createHash('sha256').update(readFileSync(`${root}/${path}`)).digest('hex') === articleGrantSha;
  } catch {
    return false;
  }
}
export function selectOperations(paths, root=process.cwd(), range={}) {
  let publicOnlyRegistration=false;
  let iqArticleSignatureOnly=false;
  if (paths.includes('backend/config/content_promotion.php') && /^[a-f0-9]{40}$/.test(range.base??'') && /^[a-f0-9]{40}$/.test(range.head??'')) {
    try {
      const read=sha=>execFileSync('git',['show',`${sha}:backend/config/content_promotion.php`],{cwd:root,encoding:'utf8'});
      publicOnlyRegistration=isPublic53OnlyPromotionRegistration(read(range.base),read(range.head))||isEqExistingOnlyPromotionRegistration(read(range.base),read(range.head))||isEqOnlyPromotionRegistration(read(range.base),read(range.head))||isIqOnlyPromotionRegistration(read(range.base),read(range.head))||isIqArticleOnlyPromotionRegistration(read(range.base),read(range.head))||isIqEqTopicOnlyPromotionRegistration(read(range.base),read(range.head));
    } catch { /* Indeterminate changes retain every conservative private consumer. */ }
  }
  if (paths.includes('backend/app/Services/ContentPromotion/PromotionContextFactory.php') && /^[a-f0-9]{40}$/.test(range.base??'') && /^[a-f0-9]{40}$/.test(range.head??'')) {
    try {
      const read=sha=>execFileSync('git',['show',`${sha}:backend/app/Services/ContentPromotion/PromotionContextFactory.php`],{cwd:root,encoding:'utf8'});
      iqArticleSignatureOnly=isPublic53OnlyContextFactoryChange(read(range.base),read(range.head))||isEqExistingOnlyContextFactoryChange(read(range.base),read(range.head))||isIqOnlyContextFactoryChange(read(range.base),read(range.head))||isIqArticleOnlyContextFactoryChange(read(range.base),read(range.head))||isIqEqTopicOnlyContextFactoryChange(read(range.base),read(range.head));
    } catch { /* Unknown Factory changes retain all private consumers. */ }
  }
  const privatePaths=paths.filter(path=>!(publicOnlyRegistration&&path==='backend/config/content_promotion.php') && !(iqArticleSignatureOnly&&path==='backend/app/Services/ContentPromotion/PromotionContextFactory.php'));
  const graph=phpConsumers(root,range);
  const unknown=paths.some(p=>/^backend\/app\/.*\.php$/.test(p)&&!graph.sources.has(p));
  const shared=unknown||paths.some(p=>!isArticleGrantMigration(p,root)&&/^backend\/(?:routes\/|bootstrap\/|database\/migrations\/|app\/(?:Http\/Middleware\/|Providers\/)|composer\.(?:json|lock)$|config\/(?:app|database|auth|cache|fap|content_packs)\.php$)/.test(p));
  const affected=(roots,inputs=[])=>shared || paths.some(p=>roots.has(p)||inputs.some(prefix=>p.startsWith(prefix)));
  const family={
    big5:graph.consumer([/\/(?:BigFivePrivateResult(?:CompileService|PackLoader)|BigFiveContentCompileService)\.php$/, /\/Services\/(?:Report|Content)\/[^/]*(?:BigFive|Big5)[^/]*\.php$/]),
    riasec:graph.consumer([/\/(?:RiasecPrivateResultCompileService|RiasecPackLoader)\.php$/, /\/Services\/(?:Report|Content)\/[^/]*Riasec[^/]*\.php$/]),
    enneagram:graph.consumer([/\/Services\/(?:Report|Content)\/[^/]*Enneagram[^/]*\.php$/]),
    eq60:graph.consumer([/\/Services\/(?:Report|Content)\/[^/]*Eq60[^/]*\.php$/]),
  };
  const publisher=graph.consumer([/\/Console\/Commands\/Packs2?Publish\.php$/, /\/Services\/Content\/ContentPackV2(?:Resolver|Materializer|RuntimeTruthService)\.php$/]);
  const familyInputs=['backend/content_packs/BIG5_OCEAN/','backend/content_packs/RIASEC/','backend/content_assets/riasec/','backend/content_packs/ENNEAGRAM/','backend/content_packs/EQ_60/'];
  const commonPublisher=shared||privatePaths.some(p=>!familyInputs.some(prefix=>p.startsWith(prefix))&&(publisher.has(p)||p.startsWith('backend/scripts/content_packs/')||p.startsWith('backend/app/Services/Content/ContentPack')))
  const input={big5:['backend/content_packs/BIG5_OCEAN/'],riasec:['backend/content_assets/riasec/','backend/content_packs/RIASEC/'],enneagram:['backend/content_packs/ENNEAGRAM/'],eq60:['backend/content_packs/EQ_60/']};
  const operations={};
  for(const [name,roots] of Object.entries(family)) operations[`${name}_private_publish`]=commonPublisher||shared||privatePaths.some(p=>roots.has(p)||input[name].some(prefix=>p.startsWith(prefix)));
  const career=graph.consumer([/\/Domain\/Career\/(?:Display|Compilation)\//,/\/Services\/Career\//]);
  const url=graph.consumer([/\/Services\/(?:SeoIntel\/UrlTruth|SeoIntel\/Sitemap|SEO\/Sitemap)/,/\/Http\/Controllers\/API\/V0_5\/SEO\/SitemapSourceController\.php$/,/\/Listeners\/QueueUrlTruthIncrementalSync\.php$/]);
  operations.career_cache=affected(career,['backend/content_assets/career/current/']);
  operations.url_truth=affected(url,['backend/content_assets/personality_public/current/','backend/content_assets/career/current/','backend/routes/','backend/app/Policies/','backend/app/Http/Controllers/API/V0_5/Cms/']);
  operations.scales_seed=shared||paths.some(p=>/^backend\/(?:database\/(?:seeders|seed_data)|app\/Console\/Commands\/.*ScalesSeed)/.test(p));
  operations.big5_tests=affected(graph.consumer([/\/(?:Big5|BigFive|NonMbtiReport)[^/]*\.php$/]),input.big5);
  operations.mbti_modes=affected(graph.consumer([/\/(?:Mbti|MBTI)[^/]*\.php$/]),['content_packages/default/','backend/content_packs/MBTI/'])||paths.some(p=>/Mbti|MBTI/.test(p)&&/tests\//.test(p));
  operations.personality_manifest=affected(graph.consumer([/\/Domain\/Personality\/Current\//]),['backend/content_assets/personality_public/current/']);
  const featureInputs=graph.closure([...graph.sources].filter(([,body])=>/FEATURE_(?:SELFCHECK_V2|LEGACY_MBTI_REPORT_PAYLOAD_V2|PAYMENT_WEBHOOK_V2|CONTENT_STORE_V2)|feature_(?:selfcheck_v2|legacy_mbti_report_payload_v2|payment_webhook_v2|content_store_v2)/i.test(body)).map(([path])=>path));
  operations.test_modes=operations.mbti_modes||affected(featureInputs,['backend/app/Services/Commerce/'])?['legacy','v2']:['legacy'];
  const packInputs=['content_packages/','backend/content_packs/','backend/content_assets/riasec/'];
  const packConsumers=graph.consumer([/\/Services\/Content\/(?:Content(?:Compile|Lint|PacksIndex|PackV2)[^/]*|(?:BigFive|Riasec|Enneagram|Eq60)[^/]*)\.php$/]);
  // The byte-proven EQ-only registration changes no private pack policy or
  // canonical-JSON behavior consumed by ContentPackV2Resolver. Keep unknown
  // config deltas and every actual pack/runtime input conservative.
  operations.content_pack_checks=unknown||privatePaths.some(p=>packInputs.some(prefix=>p.startsWith(prefix))||packConsumers.has(p));
  const intersects=(deps,p)=>deps.has(p)||[...deps].some(input=>!input.endsWith('.php')&&p.startsWith(input.replace(/\/$/,'')+'/'));
  const selected=graph.files.filter(p=>/Test\.php$/.test(p)&&paths.some(input=>intersects(graph.closure([p]),input)));
  if(operations.content_pack_checks && !selected.length) {
    // Unknown/dynamic pack readers retain the existing shared compiler/index contracts.
    selected.push(...graph.files.filter(p=>/\/(?:ContentPacksIndexArtifact|ContentPackLint)Test\.php$/.test(p)));
  }
  operations.content_test_files=selected.filter(p=>/\/(?:Content|ContentPacks|ClinicalCombo68|Riasec|Enneagram|BigFive|Report)\//.test(p)||/Content(?:Compile|Lint|Pack)/.test(graph.sources.get(p)??'')).map(p=>p.slice(8)).sort();
  if(operations.content_pack_checks && !operations.content_test_files.length) throw new Error('CONTENT_CONSUMER_SELECTION_EMPTY');
  return operations;
}

// Workflow environment and checkout inputs are consumed by PHP topology/history tests.
export function nightlyExecutionInputs(base,head,root=process.cwd()) {
 const patch=execFileSync('git',['diff','--unified=0',base,head,'--','.github/workflows/nightly.yml'],{cwd:root}).toString();
 const inputs=new Set();
 for(const line of patch.split('\n')) {
  if(!/^[+-](?![+-])/.test(line))continue;
  const key=/^[+-]\s+((?:SEO_TEST_MYSQL|RUN_DELIVERY_REDIS|REDIS)_[A-Z0-9_]+):/.exec(line)?.[1];
  if(key)inputs.add(key);
  if(/^[+-]\s+fetch-depth:/.test(line))inputs.add('git_history');
  if(/^[+-]\s+(?:DB_[A-Z_]+|MYSQL_DATABASE|php-version|extensions):/.test(line))inputs.add('*');
 }
 return [...inputs];
}

export function executionConsumes(body,inputs) {
 return inputs.some(key=>key==='*'||(key==='git_history'?/['"]git['"]\s*,\s*['"](?:show|log|diff|rev-list|merge-base|cat-file)['"]|\bgit\s+(?:show|log|diff|rev-list|merge-base|cat-file)\b|\bgit\s*\(\s*['"](?:show|log|diff|rev-list|merge-base|cat-file)['"]/.test(body??''):body?.includes(key)));
}
