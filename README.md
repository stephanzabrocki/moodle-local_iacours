# AI connector (local_iacours)

A Moodle plugin that lets a teacher connect an AI to the content of one course, without giving it the names of the students.

The plugin is an [MCP](https://modelcontextprotocol.io) server. It works with any AI client that supports MCP over HTTP with a bearer key, whatever the vendor of the model.

**Status: alpha.** It has been tested on a local Moodle only. It has not had an external security review. Do not install it on a production site before your own review.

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
- OAuth is not supported, so clients that require it cannot connect.

## Requirements

- Moodle 4.5 and PHP 8.1 or later. The plugin has not been tested on other branches of Moodle.
- [qbank_importasversion](https://moodle.org/plugins/qbank_importasversion) to change existing questions.
- Optional plugins, for the matching tools: `qtype_stack`, `mod_flashcard`, `mod_hvp`.
- HTTPS on any site other than a local test.

## Installation

1. Copy this folder to `local/iacours` in Moodle.
2. Open *Site administration > Notifications*, or run `php admin/cli/upgrade.php`.
3. In *Site administration > Plugins > Local plugins > AI connector*, enable the connector.

An upgrade from versions 0.1 and 0.2 keeps the keys, the student codes and the change log.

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

The plugin includes English and French strings.

## License

GNU GPL v3 or later. See [LICENSE](LICENSE).
