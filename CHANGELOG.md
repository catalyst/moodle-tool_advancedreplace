# Changelog

## [2025080713] - 2026-12-14

### Added

- Filter the list of searches by name, pattern or prefilter using a box above the table.

## [2025080712] - 2026-12-08

### Changed

- Batch searches by existing rows instead of ID ranges, avoiding repeated empty queries when IDs have large gaps ([#150](https://github.com/catalyst/moodle-tool_advancedreplace/pull/150))

## [2025080711] - 2026-12-08

### Changed

- Rename `CHANGES.md` to `CHANGELOG.md` and follow the [Common Changelog](https://common-changelog.org/) format

### Fixed

- Fix coding style errors (missing blank line after the file header) in `db_replace.php`, `file_replace.php` and the English language file

## [2025080710] - 2026-11-19

### Added

- Add time modified filter to database searches ([#153](https://github.com/catalyst/moodle-tool_advancedreplace/issues/153))
- Add time modified filter to file searches ([#153](https://github.com/catalyst/moodle-tool_advancedreplace/issues/153))
- Add time modified filter to the search report ([#153](https://github.com/catalyst/moodle-tool_advancedreplace/issues/153))

## [2025080709] - 2026-11-19

### Changed

- Keep IDs close together in the batch search tests ([#166](https://github.com/catalyst/moodle-tool_advancedreplace/pull/166))

## [2025080708] - 2026-11-18

### Changed

- **Breaking:** Require Moodle 4.1 (2022112800), matching the supported versions

### Fixed

- Fix replacing from a CSV failing with "Search string not found in record" when the value contains CRLF or lone CR line endings, including values that mix LF and CRLF. A search string containing line breaks is now matched ignoring line ending differences, every occurrence is replaced, and the line endings of the replacement follow the matched text ([#163](https://github.com/catalyst/moodle-tool_advancedreplace/issues/163), [#165](https://github.com/catalyst/moodle-tool_advancedreplace/pull/165))

## [2025080707] - 2026-11-10

### Changed

- **Breaking:** Restrict the plugin to site administrators; previously any user with the `moodle/site:config` capability could run searches and replacements, and the plugin's menu and settings are now hidden from everyone else
- **Breaking:** Check regular expressions when a search is saved (in the form or from the CLI) and reject invalid ones with an error. Searches saved earlier with an invalid regular expression can no longer be requeued; copy the search and correct the pattern instead. Expressions are checked with PHP's regex engine, so the database may still reject its own syntax errors
- Allow `%` and `/` in regular expressions without escaping them
- Name the file or record and the reason in the search task output when a regular expression fails while a search is running, instead of silently treating it as no match
- Show at most 500 rows per page on the search result pages
- List rows in a replacement CSV that refer to a missing table or column, or have a non-numeric id, as errors and process the rest of the file, instead of stopping with a fatal error
- Show search text in the title and breadcrumb of the search result pages as plain text, so HTML is no longer rendered
- Show values from an uploaded replacement CSV in the replacement error table as plain text, so HTML is no longer rendered
- Format search names in the search lists and result pages as plain text (multi-language names are still supported), so HTML is no longer rendered

### Added

- Record database and file searches being created, deleted or requeued in the Moodle logs
- Record bulk replacements (database or files) in the Moodle logs, with the number of rows processed and how many were replaced, skipped, already replaced or had errors; an interrupted replacement is logged and marked as interrupted. Search patterns and replaced content are recorded in the logs. Known limitation: in `helper::handle_replace_csv()` the `$replacements` variable can get very large for huge CSV files, which may hit memory limits and bloat the logs

## [2025080706] - 2026-11-10

### Added

- Declare support for Moodle 5.3 (`$plugin->supported = [401, 503]`)
