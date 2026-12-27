# Video provider checks: research note (SPEC §12.8, open question 1)

Issue #162. Research only: no code, and the plugin makes no request for this note. Mike's decision is still open; this note gives him the facts, not the answer.

## Status of this note

**Not verified against the providers' own pages.** The web fetch tool was denied in the developer session, so the facts below come from search-result snippets and third-party bug reports. Each one is labelled. Before any provider check is added to a SPEC, someone must read the provider's current documentation and confirm every status code listed here.

## Question

Should the free plugin ever check a video provider by the provider's own method (for example its oEmbed endpoint), to tell that a removed video is gone when the embed host still answers 200? (SPEC §12 F12; SPEC §12.8 Open question 1.)

## What is known

### YouTube

- **Unverified:** YouTube's official oEmbed documentation was not found by search. Third-party reports describe the endpoint as `https://www.youtube.com/oembed?url=<watch URL>&format=json`.
- **Reported (third-party, not official):** a Drupal media module treats any non-200 oEmbed response as an invalid or deleted video (a bug-report code snippet, so client behaviour, not the API contract).
- **Reported (third-party, not official):** a noembed issue reports a 401 for some unlisted videos when `maxwidth=0` and `maxheight=0` are sent; a value above zero avoided it in that reporter's tests.
- **Official, but a different API:** the YouTube Data API documents 404 `videoNotFound` and 401 for bad credentials. Those errors belong to the Data API, which needs an API key. Using it would mean an account or key, which SPEC §12.8 and AGENTS.md rule out for the free plugin.

### Vimeo

- **Vimeo help article (seen as a search snippet):** an oEmbed request for an unlisted video without its unlisted hash returns **404**.
- **Vimeo help article (seen as a snippet, unverified in full):** for private videos, the request needs the embedding domain in a header; the snippets disagree on whether a missing domain gives a 404 or a truncated response.
- **Developer reports (not official):** a 404 for a live video was reported even with a Referer header set, and a 404 has been quoted with text saying the video is private, has restricted permissions, or is still transcoding. These cannot be told apart from a removed video by status code alone.
- **Vimeo's own API** (separate from oEmbed) is needed for private-video metadata. It needs a token, which the free plugin does not have.

## What this means for the choice (facts only)

1. **A provider check is an outside request** that SPEC §10 does not list today. Any such check needs the provider and the exact request named in a SPEC change.
2. **Status codes are not a clean signal.** Both providers return 404 or 401 for cases that are not "removed" (unlisted, private, transcoding, missing header). A check that calls a video removed on one of these codes would be wrong. AGENTS.md says a link is never called broken after one failed check; a provider check would still need the three-check rule.
3. **Headers and hashes matter.** A check that works on one URL form may fail on another. Any check would need tests against real, documented responses before it ships.
4. **No key, no account, nothing about the site sent.** Any option must stay within these limits (SPEC §10, AGENTS.md "Never").

## Options for Mike (from the issue)

- **Recommended on the issue:** not before v0.1 ships; embeds stay plain links (F12 as written); research starts when first users name a provider.
- **Alternative:** research now, decide from a verified version of this note.

## Before any provider check is proposed

- Read each provider's current oEmbed documentation and record the status codes and headers it documents, with links to the pages.
- Confirm the rules above against those pages, not against snippets.
- Write the SPEC change (§10 Outside connections, readme "External services") with the provider and exact request named.

## Sources seen (search snippets only)

- Vimeo help: Overview oEmbed (help.vimeo.com, article 12427952430481)
- Vimeo help: Use oEmbed with private videos (help.vimeo.com, article 12427906892689)
- YouTube Data API errors (developers.google.com/youtube/v3/docs/errors)
- Third-party reports: an iamcal/oembed issue, a leedo/noembed issue, Drupal media issues
