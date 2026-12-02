# Reviewed trilingual blog publication

Use the signed publication path for first publication of one to three normal-sensitivity editorial blog themes, each with English, Simplified Chinese, and Taiwan Traditional Chinese pages. A change to both reviewed-blog.json and reviewed-blog-review.json under backend/content_assets/public_content_53 selects the existing content promotion workflow.

Each theme names its slug, source locale, translation group, Media Library asset key, and original media SHA-256. Each locale contains its frozen editorial package and exact CMS category ID. To reuse a private source draft, include its existing article and working revision IDs under production_draft. The environment-specific staging fields may bind an existing staging category and verified public Media Library cover variants. Staging checks the original bytes before using that projection.

The review artifact names the exact candidate file SHA-256 and records one BLOG-<slug>-<locale> entry per page, including the final body SHA-256, independent reviewer verdict, and preview verdict. Changes to any article field or media binding require a new candidate digest and matching review. The schema names are fermatmind.reviewed_blog_publication.v1 and fermatmind.reviewed_blog_publication.v1.review.

The signed workflow runs against staging before production, verifies the current identity and draft, publishes transactionally, and verifies public readback or restores the selected rows. Each published revision records automated package evidence and workflow identity. This operation has no GSC or IndexNow submission.
