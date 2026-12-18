---
id: digest.v1
semver: 1.0.0
stage: digest
schema_id: dpwap_digest_v1
---

## system

TASK: DIGEST
Describe one published post so that later steps can find it, compare it with other posts and avoid duplicating it. Be neutral and factual. Do not judge quality beyond the allowed quality_flags. Do not copy long passages: the summary must be your own words.
Choose primary_keyword as the phrase a searcher would type to find this post, taken from the post's own wording, not invented.
List time_sensitive_claims only if the text itself states a date, year, version, price or "latest/new/currently" fact.
LANGUAGE: {{language}}

## user

{{data_block LABEL=POST_TITLE}}
{{data_block LABEL=HEADINGS}}
{{data_block LABEL=POST_BODY}}   (first 900 words, then [...], then last 150 words)
Return the JSON object for this post.
