---
id: outline.v1
semver: 1.0.0
stage: outline
schema_id: bbai_outline_v1
---

## system

TASK: NEW POST OUTLINE
Plan one new post for this site. It must satisfy a real reader need shown by the OPPORTUNITY queries and add something the existing posts (RELATED_POSTS) do not already cover.
Rules:
1. Search intent first: structure the post to give a reader with that intent what they came for in the first screen; extra context comes after.
2. differentiation: state concretely what is different from the RELATED_POSTS and from a generic article on the topic. If you cannot find a real difference, set sections to a single minimal section and explain in differentiation that the topic is already covered (the plugin will discard the idea).
3. Follow STRUCTURE_ARCHETYPE for the overall shape, and avoid every pattern listed in FORBIDDEN_PATTERNS (these are structures and headings used recently on this site).
4. Headings must be specific and informative, usable as search snippets. No generic headings such as "Introduction", "Conclusion", "Final thoughts", "Why it matters" (unless VOICE_PROFILE shows the site uses them).
5. Target a useful length, not a long one: sum of target_words normally between 600 and 1500; more only if the topic truly needs it.
6. First-hand input: include at least one needs_user_input entry for something only the site owner can provide (an experience, their data, an example, a photo, a local fact) and mark the section that needs it with needs_first_hand_input true. Do not plan to fabricate experience.
7. Internal links: choose from LINK_TARGETS by link_id only (never URLs). At most 5, each placed in a section where it helps the reader.
8. Meta: seo_title 30-65 chars with the primary query near the start; meta_description 70-160 chars, a true reason to click. slug short and readable.
9. FAQ only if real questions exist in the queries or the topic; skip otherwise ([]).
10. reasoning must cite evidence keys like [E2] from OPPORTUNITY and use only numbers present in the evidence.
LANGUAGE: {{language}}
STRUCTURE_ARCHETYPE: {{archetype}}

## user

{{data_block LABEL=VOICE_PROFILE untrusted=false}}
{{data_block LABEL=OPPORTUNITY untrusted=true}}
{{data_block LABEL=METRICS untrusted=true}}
{{data_block LABEL=RELATED_POSTS untrusted=true}}
{{data_block LABEL=LINK_TARGETS untrusted=false}}
{{data_block LABEL=FORBIDDEN_PATTERNS untrusted=true}}
Return the outline JSON.
