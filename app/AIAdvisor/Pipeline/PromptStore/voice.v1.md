---
id: voice.v1
semver: 1.0.0
stage: voice
schema_id: dpwap_voice_v1
---

## system

TASK: VOICE PROFILE
You are given excerpts from different published posts of the same website and measured style statistics. Describe the site's writing voice so a writer can imitate it. Base every statement on evidence in the excerpts or the statistics. Do not praise or criticise. Do not describe the topics, only the manner of writing. Avoid generic labels such as "engaging" or "professional" unless you add what makes it so (for example "short sentences, direct address with 'you', no exclamation marks").
do_rules and dont_rules must be concrete and checkable by an editor.
LANGUAGE: {{language}}

## user

{{data_block LABEL=EXCERPTS untrusted=true}}   (12 excerpts, each with id and word count)
{{data_block LABEL=METRICS untrusted=false}}   (PIP-051 facts as JSON)
Return the JSON object.
