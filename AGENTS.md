# AGENTS.md — Repository + Codex Working Contract (MUST FOLLOW)

> This file is binding for any agent or Codex work in this repository.

## Trunk-based zero-touch delivery

- Start ordinary work on a named `codex/` branch in a clean isolated worktree created from the latest `origin/main`; never edit, clean, switch, or reuse the operator's existing workspace or uncommitted files.
- Deliver one small, demonstrable, reversible loop at a time. Run focused validation, commit intentionally, and publish with `git push origin HEAD:main`. Do not push the ordinary task branch, open a pull request, add an approval phrase, create an operation-specific workflow, or create a sidecar.
- If a concurrent main update rejects the push, fetch and rebase onto the new `origin/main`, rerun the affected checks, and push again. Force-push and non-fast-forward updates are forbidden.
- Follow the pushed exact SHA through `ci.yml` and `deploy.yml`. A delivery is complete only after its applicable exact-SHA acceptance and the Delivery closeout requirements below are satisfied.
- A failed SHA stays out of production. Diagnose it and publish a new corrective commit; do not rerun or mutate the failed SHA in place.
- The repository has four permanent workflow entrypoints: `ci.yml`, `deploy.yml`, `nightly.yml`, and `recovery.yml`. `recovery.yml` is the only manual entrypoint.
- New delivery behavior must extend the path classifier and the existing four-workflow control plane. Task-specific or manual delivery workflows are prohibited.
- Main protection must continue to prohibit deletion and non-fast-forward updates. Ordinary push admission is not a deployment verdict; exact-SHA CI, staging, production activation, and smoke evidence decide production eligibility.
- Record push, CI, staging, production, and smoke timing when those phases apply so solo-owner lead time remains observable.
- Historical branch, PR-train, required-check, approval, and retired workflow records are ignored for ordinary work unless the task explicitly asks for historical audit.

## Validated-tree fast delivery

- Declare the exact changed-file scope and stage only those paths with `git add -- <paths>`; never stage the whole worktree. Record `git write-tree` as the candidate tree SHA in the active task context after path-limited staging.
- Associate focused PHPUnit, Pint, and relevant static-check results with that tree SHA. Reuse those results when the candidate tree is unchanged; do not persist a local validation receipt, ledger, manifest, or other process artifact.
- Fetch `origin/main` and rebase the isolated task branch before final validation and commit. If upstream advanced, rerun affected checks only when upstream paths intersect the declared scope or touch `composer.lock`, PHP/Laravel behavior, database behavior, or repository-wide test/build configuration; otherwise the unchanged-tree results remain valid.
- Always repeat worktree status, staged-path scope, unstaged scoped-delta, and `git diff --cached --check` checks before commit. After commit, require `git rev-parse HEAD^{tree}` to equal the validated tree SHA.
- Use `$yeet` only when the user explicitly requests a pull request. Ordinary work continues to push the validated commit directly with `git push origin HEAD:main`.
- For an explicitly requested pull request, target 1–2 minutes from validated tree to PR creation and 30–60 seconds from merge to branch/worktree cleanup; these are performance targets, not reasons to skip validation or exact-SHA evidence.
- The no-persisted-local-validation rule does not remove immutable exact-SHA CI receipts, deployment receipts, or Controlled lane business and audit evidence.

## Solo-owner maximum efficiency

- FermatMind is developed and operated by one person. Choose the shortest safe end-to-end path and minimize branches, approvals, handoffs, duplicate artifacts, repeated validation, waiting, and operator interruptions.
- Combine steps that form one coherent, reversible, in-scope loop. Do not expand a small task into platform work, a broad refactor, a general control plane, or adjacent cleanup.
- Preserve security, production data, secrets, permissions, destructive-operation, discoverability, and recovery boundaries. These boundaries constrain the risky action only; they do not add ceremony to unrelated work.
- Begin by reading the applicable rules, real callers, existing implementation, and minimum acceptance condition, then execute. Prefer focused tests, lint/static checks, formatting, classifier checks, and `git diff --check`; reserve complete heavy suites for `nightly.yml` or a genuinely affected high-risk boundary.

## Delivery risk lanes

- **Fast lane:** documentation, rules, tests-only, dependency updates, and small low-risk fixes. Run focused CI. Documentation/rules/tests-only commits must produce a deploy-skip receipt and must not enter staging or production.
- **Product lane:** user-visible APIs and non-payment product flows. Deliver one end-to-end loop; require focused tests, static checks, build or contract checks selected by the classifier, then automatic staging and production.
- **Controlled lane:** migrations, payments, security, permissions, content authority, cache activation, and SEO/discoverability. Add the classifier-selected fail-closed checks and receipts to the same commit flow. Do not spread these controls to unrelated paths.

## Focused server deployment

- Ordinary staging/production releases perform exact-SHA admission, installed-artifact integrity, compatible migrations, atomic activation, worker reload, bounded health and affected-reader smoke, and automatic LKG recovery.
- Ordinary deployment must not run full Career coverage/repair scans, cache compaction or prewarming, full discoverability inventory checks, whole-site URL Truth snapshot/reconciliation, or generic CMS/directory inventory checks (including sitemap HTTP requests that rebuild the whole inventory). Keep valid caches; file-backed cold reads remain authoritative. Native revision-bound events own incremental URL Truth synchronization.
- Full schema/codec/identity compatibility checks belong to classifier-selected CI; full regression and consistency diagnostics belong to Nightly. Explicit content publication, real URL-set changes and recovery retain their scoped transactional, cache activation and acceptance requirements; unrelated maintenance is never added to ordinary deployment.
- A focused reader or installed-integrity failure is a deployment failure. Preserve the existing exact-SHA staging gate, hard execution budgets, immutable receipts and mutually exclusive automatic LKG branches; never skip necessary acceptance to meet a timing target.

## Delivery closeout

- Acceptance -> closeout -> final report is mandatory. A delivery is complete only after applicable acceptance and local closeout; a known deployment outcome alone is not completion. Ordinary closeout needs no additional user confirmation.
- For runtime releases, require successful exact-SHA CI, staging, production, and online acceptance before closeout. For documentation/rules/tests-only changes, require successful exact-SHA CI and deploy-skip; do not trigger staging or production. For failed or ambiguous releases, preserve the diagnostic worktree and necessary evidence while resolving the failure; do not report completion or remove the recovery context.
- Before deletion, fetch origin and verify every task commit is contained in the latest `origin/main`. Inspect tracked changes, untracked files, and ignored local configuration; merged branch ancestry alone does not prove the worktree is disposable.
- Delete delivered copies, reproducible caches, and explicitly superseded experiments owned by this task. Save useful undelivered files to the user-designated location, or the existing task delivery directory when none is designated; verify the saved bytes and report the path before removing the original. If no suitable destination exists or ownership is unclear, retain the files and report the specific reason. Do not require every draft to be committed or every file to be backed up; never merge unrelated files merely to clean the worktree.
- Never delete pre-existing user changes, the main checkout, `main`, or another active task. Preserve user-requested previews and any worktree or files still needed by another task; report the retained dependency instead of breaking it.
- Stop only temporary services started by this task and not requested to remain running. Verify process ownership and cross-task dependencies before stopping services or removing dependency directories; never kill by port alone.
- After resolving remaining files and dependencies, leave the task worktree and remove its worktree and local branch from the main checkout. Use normal removal by default; dirty-worktree removal requires explicit accounting for every remaining file under the rules above, never a blanket force-clean.
- Verify the final worktree/branch inventory and saved deliverables. The final report must include cleanup results and concrete reasons for anything retained; do not leave routine cleanup for the user or create a separate cleanup workflow, ledger, or blanket backup archive.

## Working contract

### Scope discipline

- Advance exactly one demonstrable loop per commit and keep unrelated files out of the diff.
- Do not break `backend/scripts/ci_verify_mbti.sh` coverage. Run it locally only when the changed runtime boundary, a high-risk rule, or an explicit request requires it; the heavy complete chain otherwise belongs to Nightly.
- Rules-only, documentation-only, generated-contract-only, and read-only work must not fabricate runtime steps.

### Goal execution authorization

- FermatMind is a solo-developed project. At all times, treat a concrete end-to-end execution goal as continuous authorization for safe, reversible, in-scope work. This authorization does not depend on time of day or unattended execution.
- Continue through isolated worktree creation, scoped edits, focused checks, commit, direct push, exact-SHA CI/deploy tracking, same-scope corrective commits, and cleanup without returning ordinary coordination to the operator.
- Stop only when scope or authority is materially ambiguous, user changes cannot be isolated, external permission is unavailable, or the task requires a separately controlled destructive action, secret/permission change, production data mutation that cannot prove compatibility, discoverability write outside the automatic lane, or manual recovery.
- Infrastructure or product failures proven unrelated to the current scope are evidence to report, not authorization to create an adjacent repair.

### Fixed change order when applicable

When the current implementation touches these runtime layers, change only the touched layers and preserve this order:

1. `backend/routes/api.php`
2. `backend/database/migrations/*`
3. `backend/app/Http/Middleware/FmTokenAuth.php` — database lookup and `fm_user_id` injection remain mandatory
4. Controller and service layers
5. Scripts or CI changes last, only when needed

Provide a relevant focused verification command for each touched layer. Do not invent commands for untouched layers.

### Verification and reporting

- Run focused PHPUnit coverage for changed behavior, Pint or the relevant static check for touched files, classifier/workflow contract checks when delivery rules change, and `git diff --check`.
- Before pushing changes to `backend/scripts/career/test_career_detail_pipeline.py` or its Python dependencies, match the CI setup for the Career test. Install the locked backend Composer dependencies with PHP 8.4 using `backend/scripts/ci/composer_install.sh`, and put an isolated Python virtual environment on `PATH` with the pinned, hash-verified dependencies from the **Install Career test dependency when selected** step in `.github/workflows/ci.yml`. From the repository root with Node 24 and the candidate checked out, run `GITHUB_SHA="$head_sha" node .github/trunk/run-changed-tests.mjs "$base_sha" "$head_sha" legacy "$test_report"` with the full CI baseline and candidate SHAs and a temporary report path. Confirm the report selects and successfully executes `backend/scripts/career/test_career_detail_pipeline.py`. For a dependency-only diff, use a local-only candidate that also changes the Career test so the real runner selects it.
- Before pushing changes to `.github/trunk/run-changed-tests.mjs` or its CI invocation, run `node --test .github/trunk/run-changed-tests.test.mjs .github/trunk/validate-workflows.test.mjs` with Node 24. Require both contracts to pass.
- Before pushing API route additions or changes, run both `bash scripts/export_openapi.sh --check` and `php artisan test tests/Unit/Security/SecurityGuardrailsTest.php --no-ansi` from `backend/` in the same verification pass, with PHP 8.4 and the locked Composer dependencies as in CI. Require the snapshot to match the candidate routes and the route security contract to pass.
- Run `php artisan route:list` only for route wiring, a fresh SQLite migration only for schema work, and HTTP acceptance only for an affected HTTP surface.
- Before commit and push, verify the diff contains only the declared scope. After push, bind all status checks and receipts to the exact commit SHA.
- When files change, report Added and Modified paths separately and list only checks actually run. State when runtime commands are not applicable.

## Exact-SHA CI and deployment contract

- `ci.yml` handles only `main` pushes. It always classifies the exact `github.event.before` to `github.sha` range. When runtime changes remain since the latest successful production activation, it also includes that unreleased diff and uses the earlier baseline for changed-test and migration checks. A tests-only correction must not strand a prior failed runtime release. Successful deploy-skip workflows are not production baselines; require the successful production job and activation step. Refuse indeterminate or non-forward baselines, run the union of checks for mixed scopes, and record both baselines in the immutable exact-SHA receipt.
- `deploy.yml` consumes only a successful CI result for the same SHA. It serializes staging, staging smoke, production activation, and production smoke without allowing a newer commit to overtake an activating release.
- Documentation/rules/tests-only commits stop after a successful deploy-skip receipt. They do not deploy application code.
- Staging failure leaves production unchanged. Pre-activation failure leaves the current release active. Post-activation smoke failure atomically restores the previous healthy release and process state.
- Production always follows the latest successfully verified and accepted SHA, not necessarily the newest commit on `main`.
- Backward-compatible expand migrations may run automatically only after compatibility proof. Destructive or unprovably compatible schema changes fail before apply and must be rewritten as expand/contract; old structures remain for at least seven days and two successful production versions before automated cleanup.
- Payment changes must pass contract, idempotency, signature, failure-path, sandbox, and bounded production smoke checks. Cache changes use changed-key candidate creation, validation, and atomic activation; failure retains LKG.
- SEO/discoverability actions require an actual URL-set or metadata-surface change, exact diff validation, post-deploy acceptance, and only then the allowed search submission. Body-only changes must not trigger search submission.
- `nightly.yml` owns complete heavy tests, security scans, full content consistency, dependency, and performance checks. Its failure provides diagnostics but does not roll back or block a healthy production release.

## Recovery only

- `recovery.yml` is reserved for a real production incident after automatic LKG restoration has failed. It may switch to LKG, restore an exact known SHA, or run the minimum necessary diagnosis.
- Recovery credentials live only in the recovery Environment. Ordinary CI and deployment must not use them.
- Recovery is not a daily release, content, migration, payment, SEO, cache-refresh, verification, or retry path. Never use it to bypass an exact-SHA failure.

## Repository context

- `backend/` contains the Laravel API. Important areas are `app/`, `routes/`, `config/`, `database/`, `resources/`, and `tests/`.
- `content_packages/` holds MBTI content assets; `default/` is active and `_deprecated/` is archival.
- `docs/`, `00-plan/`, `01-api-design/`, `02-db-design/`, `03-env-config/`, and `04-analytics/` hold specifications and operational evidence. `tools/` contains helper scripts.
- PHP follows PSR-12 and Laravel conventions. Use four-space indentation, LF, trailing-whitespace cleanup, and Pint for changed PHP files.
- Commit messages use `type(scope): summary`.

## Runtime and authority boundaries

### Health, smoke, and release evidence

- Keep protected health surfaces distinct: target-node loopback `/api/healthz` requires `200` with `ok=true`; non-allowlisted public `/api/healthz` must remain exactly `404`.
- Public reachability is proven through the flags API and the zh-CN Big Five Hub Personality API. The Personality response must expose a valid 64-character `source_hash`.
- Public scale lookup smoke may retry only through `backend/scripts/deploy/verify_scale_lookup.sh` with repository-bounded attempts and timeouts. Persistent transport failure, malformed JSON, `ok != true`, or a mismatched `primary_slug` fails closed.
- Deployment evidence must be immutable, sanitized, bound to the exact repository/SHA/run/attempt, and must never expose private topology, raw response bodies, secrets, or remote paths.

### Cache and projection consistency

- Derived caches are not content authority. Publish cache candidates through validate-then-atomic-activate semantics and retain a readable LKG.
- Sitemap and Career warming are bounded derived-cache operations. Their failure must not corrupt active pointers, expose raw output, or silently replace authoritative validation.
- Anonymous org-0 Big Five and Enneagram collection reads must verify stable fence, pointer, payload schema, and current projection discriminator. Valid active reads are lock-free; only publication, invalidation, and fence rotation may take write locks.
- Database or projection failure may use only a stable, current-discriminator LKG payload. Otherwise fail closed.

### Database, payments, and permissions

- Never auto-reverse a migration. Automatic schema evolution is expand-first and must preserve application rollback compatibility.
- Payment, order, subscription, receipt, refund, entitlement, webhook, signature, and idempotency invariants are security boundaries and require their focused contract coverage.
- Secrets, SSH identities, sudo policy, repository permissions, Environment credentials, and production routing values must remain least-privilege, masked, and outside repository output.
- Production MFA and approval records remain tenant-bound operational authority. Generic code deployment must not fabricate, bypass, or mutate those records.

### CMS and content authority

- Backend CMS/database authority, repository content packages, public projections, and derived caches are distinct. A deploy or cache warm must not silently become publication authority.
- Career identity is the fixed manifest-bound set of 1046 canonical slugs and their validated JSON files: one slug is one independent career, with en/zh-CN/zh-TW language versions. O*NET/SOC codes are fact-source/crosswalk references only and may be shared; never merge, deduplicate, redirect, or reject a fixed slug based on those codes. Manifest identity aliases may contain only historical URLs outside that fixed set targeting a validated Current slug.
- Career Current 正文权威仅为 `backend/content_assets/career/current/manifest.json` 绑定的 1046 个 canonical slug 目录与 3138 个 `career.detail.content.v3` 三语页面；契约、manifest schema 和字段 ownership 分别由 `career-content-v3-current.v1.json`、`career-content-v3-current-manifest.v1.schema.json` 和 `career-content-v3-current-field-ownership.v1.json` 约束。旧 10 模块 × 64 分片和 flat projection 均非 Current，DB/cache/API 的 presentation_v1/v2 仅是 manifest hash 绑定的兼容派生层。
- Career Current 的 1046 个 canonical slug 均已具备 en/zh-CN/zh-TW enhanced 正文；后续迭代必须保持三语文件与 URL 身份完整，运行时不得回退展示旧 DB/cache 正文。
- Career Current 的完整 3138 页 package/codec/容量扫描只在既有 CI Career job 执行。staging 保持其已发布 30×2 compatibility cohort 的环境 smoke，不要求镜像 production 1046 条兼容行。Career 分类命中的 production 候选必须绑定同一 SHA 的成功 CI 全量 schema/身份/正文资格校验，在 migration、symlink 和 publisher 前只读验证已安装 manifest 及全部 1046×3 文件字节/大小/哈希；不在服务器重复 schema、codec 或正文全量解析。缺失 CI 证据或安装字节不符时不得激活或运行 publisher。production 不重复生成派生页面或强制填满缓存；publisher 只读校验已激活的完整文件字节与 manifest 绑定。详情冷缓存须回源有效文件，缓存不可覆盖正文或使无效文件通过；业务发布状态与 manual hold 仍必须检查。
- Personality Current 正文权威仅为 `backend/content_assets/personality_public/current/manifest.json` 绑定的 295 个三语公开身份与 885 个 `personality.page.content.v1` 页面文件。激活前它们是只读等价基线；按页面族激活后，DB/cache/旧 batch JSON 与 MBTI comparison overlay 只能提供兼容传输，不能覆盖 Current 正文。历史别名继续仅作 redirect，不得进入 manifest、canonical、hreflang、sitemap 或 llms。
- Exact-package content promotion must validate manifest, digests, schema, locale, readback, public QA, and rollback compatibility. Transaction failure rolls back the whole write and leaves the cache pointer unchanged.
- Generic content publication is prohibited. Only the explicitly scoped, classifier-governed content path may write the exact validated package; it must not broaden into discoverability actions unless the URL or search surface actually changed.
- Independently reviewed ordinary trilingual blog first-publication uses the signed [reviewed blog package](backend/docs/seo/reviewed-blog-publication.md) selected by the existing content promotion workflow. It records automated package evidence for the exact revisions and retains separate human review for the interactive CMS path and higher-sensitivity work.
- Big Five and Enneagram description-only edits are text-only authority changes: preserve identity, score topology, assignments, relations, slugs, aliases, and public structure. Historical aliases are redirect-only and must never appear in canonical URLs, sitemap inventory, or alternate-link output.
- The sole editable private Enneagram result authority is `backend/content_packs/ENNEAGRAM/v2/registry`; its `en/` directory is the English locale of the same package. Do not create a later registry version or maintain E105/FC144 editorial copy separately. Runtime releases remain immutable and hash-addressed.
- `public_topic_edges` is the sole runtime authority for public topic-to-hub edges. Publication must validate endpoint eligibility, normalized locale, relation type, sort order, and the exact approved scope before commit.
- DailyGiving share-proof work must keep proof tokens non-PII and non-secret, use the documented hash identity, keep proof routes noindex, and avoid implying that proof is content publication or discoverability authority.
- Chinese private RIASEC result copy has one logical repository authority: the source set declared by `backend/content_assets/riasec/compiled/manifest.json`. Runtime payloads, report/PDF/history/compare/share surfaces, and tests must consume that source set or `compiled/private_result.compiled.json`; PHP/TypeScript literals, QA freezes, snapshots, and fixtures are never competing copy authority. Compilation must fail closed on missing files, schema/locale/fallback violations, or incomplete R/I/A/S/E/C, pair, Top3, 60Q/140Q, quality, and secondary-surface coverage. Generated manifest/artifact files are compiler-owned and must not be edited manually.

## Historical only — not ordinary delivery

- PR-train ledgers, branch names, review records, required-status receipts, approval phrases, retired workflow names, exact one-off SHA exceptions, and old content-package credentials are audit history only.
- They apply only when a task explicitly asks to investigate or preserve that historical event. They never authorize an ordinary branch, PR, manual dispatch, production mutation, retry, rollback, or new exception.
- Historical details remain available in Git history and repository evidence. Do not copy them into active delivery rules or revive them as a control plane.
