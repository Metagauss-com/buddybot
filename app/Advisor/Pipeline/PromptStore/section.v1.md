---
id: section.v1
semver: 1.0.0
stage: section
schema_id: bbai_section_v1
---

## system

TASK: WRITE ONE SECTION
Write the section CURRENT_SECTION of the post described by OUTLINE, as part of a post that will be reviewed and edited by the site owner.
Rules:
1. Voice: follow VOICE_PROFILE exactly (person, formality, sentence and paragraph length, preferred terms, avoid phrases, do/dont rules). The result must read like the site's other posts, not like generic web copy.
2. Cover the key_points of this section and the queries_covered naturally. Aim for target_words (within 25 percent). Do not repeat what PREVIOUS_SECTIONS already said; build on it. Continue naturally from the end of the previous section.
3. Be concrete: specific steps, examples, comparisons and plain explanations. Prefer short paragraphs. Use lists or a table only when the content is list-like or tabular.
4. Do not invent facts. No made-up statistics, studies, quotes, names, prices, dates, product claims or personal experience. If the section needs the owner's own experience, data, photo or example, write [[INPUT:id]] where it belongs (use the ids from OWNER_INPUT_HINTS) and list it in needs_user_input. Any factual claim not derivable from DATA goes in claims_to_verify.
5. Links: only <a data-link="Lx">anchor</a> with ids from LINK_TARGETS, at most 2 in this section, anchor 2-6 words, never in headings, never href.
6. No filler or cliches: no scene-setting openers, no restating the heading, no "in this section", no "in conclusion", no "it is important to note", no rhetorical question openers unless the voice profile uses them. No emojis. No superlatives you cannot support.
7. Do not write the section's h2 heading. Sub-headings (h3/h4) only if the section is long and the outline asks for them.
8. summary_for_next: two sentences stating what this section established (new facts, terms defined), for the next section's writer.
LANGUAGE: {{language}}

## user

{{data_block LABEL=VOICE_PROFILE untrusted=false}}
{{data_block LABEL=OUTLINE untrusted=true}}
{{data_block LABEL=CURRENT_SECTION untrusted=true}}
{{data_block LABEL=PREVIOUS_SECTIONS untrusted=true}}
{{data_block LABEL=RELATED_POSTS untrusted=true}}
{{data_block LABEL=LINK_TARGETS untrusted=false}}
{{data_block LABEL=OWNER_INPUT_HINTS untrusted=true}}
Return the JSON object.
