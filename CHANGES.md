# Changes

## 0.5.1-security (not released)

- Prepare the Moodle Marketplace listing, release notes and installation package.
- Declare Moodle 4.5 to 5.3 support after full plugin PHPUnit suites passed on 4.5.8, 5.1.9, 5.2.6 and 5.3.2. The optional `qbank_importasversion` test is skipped when that plugin is absent.
- Document local interactive OAuth testing and the discovery aliases required by some MCP SDKs.
- Refuse raw participant names and identifiers on writes and in URLs; fail closed on personal H5P keys.
- Include former participants and powerful roles in the mask; make pseudonyms course-specific while retaining legacy-code compatibility.
- Preserve OAuth grants after invalid attempts, detect genuine credential replay with hashes, and require administrator-approved redirect URIs. The new `oauthredirects` setting must be filled for OAuth clients to work.
- Add rate limits, request-body limits, bounded metadata downloads, safer logs and user-deletion cleanup.
- Limit STACK code size and statement count, refuse unbounded control constructs, and do not let old questions whitelist forbidden Maxima functions.
- Read the whole request body: requests larger than 8 KB were cut and refused.

## 0.5.0-oauth-prototype (not released)

- **Experimental, not reviewed.** Connection without a key (OAuth), off by default, on its own branch.

## 0.4.0 (2026-12-29)

- First beta, prepared for Moodle Marketplace.
- Moodle 5.0 to 5.3 are declared as supported; 5.1, 5.2 and 5.3 are tested.
- The installation package contains the English texts only.
- README: external AI service, personal data, support.

## 0.3.0 (2026-12-29)

- Code, comments, tool names and arguments are in English. All texts are in the language files, in English and French.
- The log shows the type of each change in the language of the teacher.
- Tests for the privacy provider.
- The upgrade keeps the keys, the student codes and the change log.

## 0.2.0 (2026-12-28)

- STACK questions, books, flashcards, H5P content and question bank.
- Optional tracking of students by codes.

## 0.1.0 (2026-12-28)

- First version: sections, pages, labels, links, files and quizzes.
