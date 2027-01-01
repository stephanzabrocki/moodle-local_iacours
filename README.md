# AI connector (local_iacours)

A Moodle plugin that lets a teacher connect an AI to the content of one course, without giving it the names of the students.

The plugin is an [MCP](https://modelcontextprotocol.io) server. It works with any AI client that supports MCP over HTTP with a bearer key, whatever the vendor of the model.

**Status: alpha.** It has been tested with Claude, Mistral and ChatGPT on a local Moodle. It has not had an external security review: do your own review and test it on a non-production site before any production use.

## What the AI can do

- Read and change sections, pages, labels, links, files, quizzes and assignment descriptions.
- Create and correct multichoice, numerical and STACK questions, in a quiz or in the question bank.
- Create and change books and flashcards. Change an H5P content, or duplicate one.

Whatever the AI creates is hidden from students, except a card added to a deck that is already visible. The AI has no tool to delete an activity. The teacher sees every change in a log and can restore the previous version of a changed item.

## How the students are protected

- The AI can only call a closed list of 24 tools. None of them gives access to participants, groups, grades, submissions, attempts or forums.
- If the name, address, username or number of an enrolled person appears in a course text, Moodle replaces it with a code before sending the text. It restores the name when the AI writes the text back.
- The AI cannot add a script, and known participant names or identifiers are refused in web addresses.
- A key works for one teacher and one course. It expires, can be deleted at any time, and stops working when the teacher loses the capabilities. Only a hash of the key is stored.

An option, off by default, adds 3 read-only tools that track students by codes such as `ETU-7K2B`. An administrator opens it for the site, then the teacher opens it for a key. It needs at least 5 students. Coded data is still personal data under the GDPR.

### Known limits

- A nickname, a misspelled name or the name of someone who is not recognised in the course data is not masked. Raw names and identifiers already known to the mask are refused when the AI writes them back.
- A name that is also a common French word is only masked when it has a capital letter. The list of common words is French only.
- File contents are not read, but file names are sent, after masking.
- H5P content containing a personal name or identifier in a key is refused instead of being sent to the AI. Unknown or orphaned `anonym_…` codes are refused as well.
- STACK code is limited in size and statement count. Unbounded loops and other control constructs are refused, including when they were present in an old question.
- Pseudonyms are specific to one course, but they remain personal data: this is pseudonymisation, not anonymisation.

## External AI service

The plugin contains no AI and does not call an AI provider. It does fetch administrator-approved OAuth client metadata when needed. The teacher connects an AI client of their choice, which then calls Moodle. Without a client, the plugin installs normally and does nothing.

- The AI client and its account come from a third party, which may charge for them. The plugin itself is free, with no paid feature.
- Keys and OAuth tokens are bearer credentials created in Moodle. No AI provider key is stored in Moodle.
- The course texts read by the AI leave Moodle for the service chosen by the teacher. Check its terms, and use an AI hosted by your institution if you need to.

## Personal data

| Data | Where it goes |
| --- | --- |
| Keys: teacher, name of the key, creation, expiry and last use | Stored in Moodle |
| OAuth connections: teacher, client, creation, expiry, last use and credential hashes | Stored in Moodle |
| Change log: teacher, tool, changed item, previous content | Stored in Moodle |
| Student codes, only if tracking is used | Stored in Moodle |
| Course texts, with the names of enrolled people replaced by codes | Sent to the AI service |
| Code, last visit, completed activities and quiz scores, only if tracking is open | Sent to the AI service |

The plugin implements the Moodle Privacy API: this data can be exported and deleted with the standard tools. People related to the course, including teachers and former participants, are pseudonymised when recognised. Course deletion and user deletion also remove the connector's records.

## Experimental: connection without a key (OAuth)

> **Warning.** OAuth is an alpha feature and has not had an external security review. Test it on a non-production site before any production use.

An AI asks for access, Moodle shows the teacher a page to allow or refuse it, and the AI receives temporary access. It follows the [authorization part of the MCP specification of 2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization). Keys still work as before.

1. An administrator ticks *Allow connections without a key* in the settings. It is off by default and needs HTTPS, except on `localhost`.
2. The administrator approves each return address explicitly in *Approved OAuth return addresses*, one `client_id|redirect_uri` pair per line. For example: `https://ai.example/oauth/client.json|https://ai.example/callback`. Without this approval, the client is refused; its metadata cannot add a return address by itself. After upgrading an existing prototype, configure this before expecting OAuth to work.
3. In a course, *AI connector* shows the address of this course: `https://your-moodle/local/iacours/mcp.php/12`. The teacher adds it to the AI as a connector.
4. The teacher logs in to Moodle as usual, chooses a lifetime and accepts. The course page lists the connections and can end them at any time.

| Protection | How |
| --- | --- |
| Which AI services | Only the `client_id` addresses listed by the administrator, and only return addresses explicitly approved in `client_id|redirect_uri` pairs. No dynamic registration. |
| Stolen code | Valid 2 minutes, once, and only with the PKCE proof (S256). An invalid attempt does not revoke the code. |
| Stolen token | Valid 1 hour, for one teacher and one course. Renewed with a refresh token that changes each time. |
| Replayed code or refresh token | A genuine replay closes the connection; a simple wrong parameter does not. Only hashes of old credentials are kept for this check. |
| Database leak | Only hashes of codes and tokens are stored. |
| Request flood | Fixed-window rate limits and a configurable maximum request-body size are applied. |
| Teacher leaves the course | Rights and administrator approvals are checked on every call. |

The basic limits are 30 token requests per minute and IP, 120 MCP requests per minute and IP, and 30 authorization requests per minute and user/IP. The maximum request body defaults to 10 MiB and can be changed in the plugin settings (capped at 50 MiB).

Not done:

- No external security review. The rate limiter is a basic fixed-window control, not a substitute for a Web Application Firewall.
- Tested on local Moodle 4.5.8 with Claude Code using interactive OAuth and a local metadata/callback service. No test yet with claude.ai or ChatGPT cloud services, which need a Moodle reachable over HTTPS.
- A change of password in Moodle does not end the connections.
- If the answer to a renewal is lost on the network, the teacher has to connect again.
- The server metadata is published under the plugin (`oauth.php/.well-known/openid-configuration`). SDKs that request root `/.well-known/...` addresses also need web-server aliases to these endpoints; the local Claude Code test used such aliases. The web server must pass the end of the path to PHP, as Moodle already asks for its *slash arguments*.
- The MCP server itself speaks the protocol versions up to 2025-11-25, not yet 2026-07-28.

## Requirements

- Moodle 4.5 to 5.3. Full plugin PHPUnit suites passed on 4.5.8, 5.1.9, 5.2.6 and 5.3.2. On 5.1–5.3, PHPUnit 11 reports 10 doc-comment deprecations and one optional `qbank_importasversion` test is skipped when that plugin is absent. Moodle 5.0 is in the declared range but was not tested separately. Optional STACK, flashcards and H5P integrations have only been exercised on Moodle 4.5.
- PHP 8.1 or later, with PostgreSQL or MySQL.
- [qbank_importasversion](https://moodle.org/plugins/qbank_importasversion) to change existing questions. Everything else works without it.
- Optional plugins, for the matching tools: `qtype_stack`, `mod_flashcard`, `mod_hvp`.
- HTTPS on any site other than a local test.

## Installation

1. In *Site administration > Plugins > Install plugins*, upload the ZIP package. You can also copy this folder to `local/iacours`, then open *Site administration > Notifications*.
2. In *Site administration > Plugins > Local plugins > AI connector*, enable the connector.

An upgrade from an older version keeps the keys, the student codes and the change log.

## Use

1. In a course, open *More > AI connector* and create a key. Copy it: it is shown only once.
2. In the AI client, add an MCP server over HTTP:
   - address: `https://your-moodle/local/iacours/mcp.php`
   - header: `Authorization: Bearer <key>`

A site can stop all the keys at once by disabling the connector.

## Development

```
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_iacours_testsuite
moodle-plugin-ci phpcs --max-warnings 0 local/iacours
```

Build the installation package, which leaves out the French texts because Moodle distributes translations through [AMOS](https://lang.moodle.org):

```
git archive --prefix=iacours/ -o local_iacours.zip HEAD
sha256sum local_iacours.zip
```

The ZIP must contain one top-level `iacours/` folder, with `version.php` at `iacours/version.php`. See `MARKETPLACE.md` in the source repository for the listing draft and the remaining submission checks.

## Support

Report a bug or ask for a feature in the [issue tracker](https://github.com/stephanzabrocki/moodle-local_iacours/issues). Never include a key, a student name or a course backup.

## License

GNU GPL v3 or later. See [LICENSE](LICENSE).
