# Moodle Marketplace submission draft

## Listing identity

- Name: AI connector
- Plugin type: Local plugin
- Frankenstyle component: `local_iacours`
- Release: `0.5.1-security`
- Build number: `2026123001`
- Maturity: Alpha
- Supported Moodle versions: 4.5 to 5.3
- PHP: 8.1 or later
- Price: Free
- License: GNU GPL v3 or later
- Source repository: https://github.com/stephanzabrocki/moodle-local_iacours
- Issue tracker: https://github.com/stephanzabrocki/moodle-local_iacours/issues
- Documentation: https://github.com/stephanzabrocki/moodle-local_iacours/blob/main/README.md

## Short description

Connect an MCP-compatible AI client to one Moodle course with teacher-controlled access, a change log and pseudonymisation of recognised student names.

## Full description

AI connector lets a teacher connect an AI client to the content of one Moodle course without giving the client direct access to participant lists, grades, submissions, attempts or forums.

The plugin is an MCP server over HTTP. It supports bearer keys scoped to one teacher and one course, plus an administrator-controlled OAuth option. Available tools can read and change course sections, pages, labels, links, files, quizzes, assignment descriptions, books, flashcards, H5P content and questions. New content is hidden from students by default, and the teacher can review and restore changes in the activity log.

Recognised names and identifiers of course participants are replaced by course-specific codes before course text is sent to the AI. This is pseudonymisation, not anonymisation: coded data remains personal data. Optional read-only tracking is disabled by default and also uses codes.

The plugin contains no AI model and does not call an AI provider itself. The teacher chooses the MCP-compatible client and its provider. Course texts leave Moodle for that selected service. The plugin is free; the third-party AI client or account may have its own cost.

This is an alpha release. It has not had an external security review. Test it on a non-production site and review the known limits in the README before production use.

## Installation and setup

1. Download the release ZIP. It contains one top-level `iacours` folder with `version.php` inside it.
2. In Moodle, open Site administration > Plugins > Install plugins and upload the ZIP.
3. Open Site administration > Notifications to complete the installation or upgrade.
4. Open Site administration > Plugins > Local plugins > AI connector and enable the connector.
5. In a course, open More > AI connector and create a key. Copy the key immediately; it is shown only once.
6. In the AI client, add the course MCP address and an `Authorization: Bearer <key>` header.

OAuth is optional and disabled by default. Before enabling it, the administrator must approve each OAuth client and redirect URI explicitly. HTTPS is required except on localhost. See the README for the discovery aliases required by some MCP clients.

Upgrading from an older version preserves keys, student codes and the change log. After upgrading an OAuth prototype, configure the approved redirect URIs before using OAuth.

## Requirements and dependencies

- Moodle 4.5 to 5.3 and PHP 8.1 or later.
- PostgreSQL or MySQL.
- HTTPS on any site other than a local test.
- `qbank_importasversion` only to change existing questions.
- Optional `qtype_stack`, `mod_flashcard` and `mod_hvp` for the matching tools.

Moodle 5.0 is inside the declared supported range but was not tested separately. Optional STACK, flashcards and H5P integrations were exercised on Moodle 4.5 only.

## Privacy and reviewer information

The plugin implements the Moodle Privacy API for export and deletion. The README lists all stored and transmitted data. No AI-provider key is stored in Moodle. Only hashes of bearer keys and OAuth credentials are stored.

No provider subscription or demo API key is required to install the plugin. A reviewer can create a course key locally. Testing the optional OAuth flow requires an MCP client and administrator-approved client metadata and redirect URIs; no official cloud AI-provider test is claimed.

Do not put real keys, student names, course backups or other personal data in screenshots or reviewer notes.

## Release notes

See `CHANGES.md` for the complete 0.5.1-security notes. The main changes are course-scoped pseudonymisation improvements, administrator-approved OAuth clients and redirect URIs, PKCE and replay protection, request limits, privacy cleanup and STACK safeguards.

## Validation evidence

The validation recorded in PR #2 for commit `78acd33` reports:

- Moodle 4.5.8: PHPUnit 105 tests and 490 assertions, PHPCS 36/36 files, and PHP lint on 36 files.
- Moodle 5.1.9, 5.2.6 and 5.3.2: PHPUnit exit code 0, 105 tests and 485 assertions, one optional `qbank_importasversion` skip and 10 doc-comment deprecations.
- Local interactive OAuth tested with a Node.js client and an isolated local client profile.

These results do not replace installation of the exact release ZIP or the automated Marketplace checks.

## Remaining steps before submission

- [ ] Install the exact release ZIP on a clean Moodle 4.5 test site.
- [ ] Upgrade a test site from the previously submitted Marketplace version using the exact release ZIP.
- [ ] Capture real screenshots from that test site, without keys or personal data.
- [ ] Add the screenshots, support details and final listing text in the Marketplace dashboard.
- [ ] Complete the Marketplace archive validation and Moodle plugin CI checks.
- [ ] Address reviewer feedback, then publish the listing manually after approval.

## Screenshots to prepare

1. The plugin settings page, with the connector enabled and optional features shown in their default state.
2. The course AI connector page and key-creation form, with every key and identifier redacted.
3. The change log showing a content change and the restore action.
4. The OAuth approval page only if OAuth is highlighted in the listing, with client secrets and personal data redacted.
