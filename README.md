# AI connector (local_iacours)

A Moodle plugin that lets a teacher connect an AI to the content of one course, without giving it the names of the students.

The plugin is an [MCP](https://modelcontextprotocol.io) server. It works with any AI client that supports MCP over HTTP with a bearer key, whatever the vendor of the model.

**Status: beta.** It has been tested with Claude, Mistral and ChatGPT on a local Moodle. It has not had an external security review: do your own review before you install it on a production site.

## What the AI can do

- Read and change sections, pages, labels, links, files, quizzes and assignment descriptions.
- Create and correct multichoice, numerical and STACK questions, in a quiz or in the question bank.
- Create and change books and flashcards. Change an H5P content, or duplicate one.

Whatever the AI creates is hidden from students, except a card added to a deck that is already visible. The AI has no tool to delete an activity. The teacher sees every change in a log and can restore the previous version of a changed item.

## How the students are protected

- The AI can only call a closed list of 24 tools. None of them gives access to participants, groups, grades, submissions, attempts or forums.
- If the name, address, username or number of an enrolled person appears in a course text, Moodle replaces it with a code before sending the text. It restores the name when the AI writes the text back.
- The AI cannot add a script, or place a name in a web address.
- A key works for one teacher and one course. It expires, can be deleted at any time, and stops working when the teacher loses the capabilities. Only a hash of the key is stored.

An option, off by default, adds 3 read-only tools that track students by codes such as `ETU-7K2B`. An administrator opens it for the site, then the teacher opens it for a key. It needs at least 5 students. Coded data is still personal data under the GDPR.

### Known limits

- A nickname, a misspelled name or the name of someone who was never enrolled is not recognised.
- A name that is also a common French word is only masked when it has a capital letter. The list of common words is French only.
- File contents are not read, but file names are sent, after masking.
- An AI that writes a name in the course and then reads the text again would learn whether this name belongs to an enrolled person.

## External AI service

The plugin contains no AI and calls no external service. The teacher connects an AI client of their choice, which then calls Moodle. Without a client, the plugin installs normally and does nothing.

- The AI client and its account come from a third party, which may charge for them. The plugin itself is free, with no paid feature.
- The only credential is the key that the teacher creates in Moodle. No AI provider key is stored in Moodle.
- The course texts read by the AI leave Moodle for the service chosen by the teacher. Check its terms, and use an AI hosted by your institution if you need to.

## Personal data

| Data | Where it goes |
| --- | --- |
| Keys: teacher, name of the key, creation, expiry and last use | Stored in Moodle |
| Change log: teacher, tool, changed item, previous content | Stored in Moodle |
| Student codes, only if tracking is used | Stored in Moodle |
| Course texts, with the names of enrolled people replaced by codes | Sent to the AI service |
| Code, last visit, completed activities and quiz scores, only if tracking is open | Sent to the AI service |

The plugin implements the Moodle Privacy API: this data can be exported and deleted with the standard tools. The names of the teachers who edit the course are not masked.

## Experimental: connection without a key (OAuth)

> **Warning.** This branch is a prototype. Nobody has reviewed its security. Do not install it on a production site.

An AI asks for access, Moodle shows the teacher a page to allow or refuse it, and the AI receives temporary access. It follows the [authorization part of the MCP specification of 2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization). Keys still work as before.

1. An administrator ticks *Allow connections without a key* in the settings. It is off by default and needs HTTPS, except on `localhost`.
2. In a course, *AI connector* shows the address of this course: `https://your-moodle/local/iacours/mcp.php/12`. The teacher adds it to the AI as a connector.
3. The teacher logs in to Moodle as usual, chooses a lifetime and accepts. The course page lists the connections and can end them at any time.

| Protection | How |
| --- | --- |
| Which AI services | Only the `client_id` addresses listed by the administrator (Client ID Metadata Documents). No dynamic registration. |
| Stolen code | Valid 2 minutes, once, and only with the PKCE proof (S256). |
| Stolen token | Valid 1 hour, for one teacher and one course. Renewed with a refresh token that changes each time. |
| Copied refresh token | Using an old one closes the connection. |
| Database leak | Only hashes of codes and tokens are stored. |
| Teacher leaves the course | Rights are checked on every call. The same goes for the list of accepted AI services. |

Not done:

- No external security review, and no limit on the number of requests.
- Tested on a local Moodle 4.5.8 with Claude Code and the official TypeScript MCP SDK only. No test yet with claude.ai or ChatGPT, which need a Moodle reachable over HTTPS.
- A change of password in Moodle does not end the connections.
- If the answer to a renewal is lost on the network, the teacher has to connect again.
- The server metadata is only published under the plugin (`oauth.php/.well-known/openid-configuration`), the last address that clients try. The web server must pass the end of the path to PHP, as Moodle already asks for its *slash arguments*.
- The MCP server itself speaks the protocol versions up to 2025-11-25, not yet 2026-07-28.

## Requirements

- Moodle 4.5 to 5.3, tested on 4.5, 5.1, 5.2 and 5.3. The tools for STACK, flashcards and Interactive Content (`mod_hvp`) have only been tested on Moodle 4.5.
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
```

## Support

Report a bug or ask for a feature in the [issue tracker](https://github.com/stephanzabrocki/moodle-local_iacours/issues). Never include a key, a student name or a course backup.

## License

GNU GPL v3 or later. See [LICENSE](LICENSE).
