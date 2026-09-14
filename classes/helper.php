<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace tool_advancedreplace;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/question/engine/bank.php');


use core\exception\moodle_exception;
use core_text;
use csv_import_reader;
use database_column_info;
use progress_bar;
use tool_advancedreplace\db_search;

/**
 * Helper class to search and replace text throughout the whole database.
 *
 * @package    tool_advancedreplace
 * @copyright  2024 Catalyst IT Australia Pty Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class helper {
    /** @var string ALL_COLUMNS Flag to indicate we search all columns in a table **/
    const ALL_COLUMNS = 'all columns';

    /** @var array SKIP_TABLES Additional tables that should always be skipped. Most are already handled by core. **/
    const SKIP_TABLES = [
        db_search::TABLE,
        'search_simpledb_index',
    ];

    /** @var string Delimiter used when building PCRE patterns from user supplied expressions. */
    const REGEX_DELIMITER = '%';

    /** @var string PCRE modifiers used when matching database search results in PHP. */
    const DB_REGEX_MODIFIERS = '';

    /**
     * @var int Maximum number of rows to scan per query when searching a table/column.
     *
     * Some columns (e.g. large JSON/text blobs) can contain very large values. If a single query scans
     * the whole table, the database may need to detoast/decompress many large values within one query
     * execution, which can exceed internal memory allocation limits (e.g. PostgreSQL's ~1GB single
     * allocation limit). Searching in bounded id-range windows keeps the amount of data handled by any
     * one query execution bounded, regardless of how much heavy data a table/column contains.
     *
     * A static property (rather than a constant) so tests can override it to exercise batching logic
     * without needing to insert thousands of rows.
     **/
    public static int $searchbatchsize = 500;

    /**
     * Builds a PCRE pattern while preserving quoted literals containing the pattern delimiter.
     *
     * Any occurrence of the delimiter which is not already escaped is escaped, so the expression
     * cannot terminate the pattern early or inject modifiers.
     *
     * @param string $expression the regular expression, without delimiters
     * @param string $modifiers PCRE modifiers to append
     * @return string the full PCRE pattern
     */
    public static function build_regex(string $expression, string $modifiers = ''): string {
        $delimiter = self::REGEX_DELIMITER;

        // Tokens: a \Q...\E quoted literal (ending at the first \E, or the end of the expression),
        // an escape sequence, or any other single character.
        $tokens = '/\\\\Q(.*?)(\\\\E|\z)|\\\\.?|./s';
        $pattern = preg_replace_callback($tokens, function (array $m) use ($delimiter): string {
            if (isset($m[1])) {
                // Backslashes are literal inside a quote, so the delimiter can't be escaped there.
                // Step out of the quote, escape it, and step back in.
                return '\\Q' . str_replace($delimiter, '\\E\\' . $delimiter . '\\Q', $m[1]) . $m[2];
            }
            // Escape a bare delimiter; escape sequences (including an escaped delimiter) pass through unchanged.
            return $m[0] === $delimiter ? '\\' . $delimiter : $m[0];
        }, $expression);

        return $delimiter . $pattern . $delimiter . $modifiers;
    }

    /**
     * Checks whether a user supplied expression compiles as a regular expression.
     *
     * @param string $expression the regular expression, without delimiters
     * @param string $modifiers PCRE modifiers to append
     * @return bool
     */
    public static function is_valid_regex(string $expression, string $modifiers = ''): bool {
        // Suppress the warning PHP emits for an invalid pattern; the false return value is what we check.
        return @preg_match(self::build_regex($expression, $modifiers), '') !== false;
    }

    /**
     * Describes the last PCRE error, for reporting matching failures such as backtrack limit exhaustion.
     *
     * @return string
     */
    public static function get_regex_error(): string {
        // The preg_last_error_msg() function is PHP 8.0+, so fall back to the error code on PHP 7.4.
        // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.preg_last_error_msgFound
        return function_exists('preg_last_error_msg') ? preg_last_error_msg() : (string) preg_last_error();
    }

    /**
     * Get columns to search for in a table.
     *
     * @param db_search $search persistent record
     * @param string $table The table to search.
     * @param array $searchingcolumns The columns to search.
     * @return array The columns to search.
     */
    private static function get_columns(db_search $search, string $table, array $searchingcolumns = []): array {
        global $DB;

        // Skip tables that are in the skip list.
        $skiptables = $search->get_all_skiptables();
        if (in_array($table, $skiptables)) {
            return [];
        }

        // Get the columns in the table.
        $columns = $DB->get_columns($table);

        // Make sure the table has id field.
        // There could be some custom tables that do not have id field.
        $hasid = false;
        foreach ($columns as $col) {
            if ($col->name == 'id') {
                $hasid = true;
                break;
            }
        }

        // Do not search if the table does not have id field.
        if (!$hasid) {
            return [];
        }

        // Skip columns that are in the skip list.
        $skipcolumns = $search->get_all_skipcolumns();
        $columns = array_filter($columns, function ($col) use ($skipcolumns) {
            return !in_array($col->name, $skipcolumns);
        });

        // Only search the specified columns.
        if (!in_array(self::ALL_COLUMNS, $searchingcolumns)) {
            $columns = array_filter($columns, function ($col) use ($searchingcolumns) {
                return in_array($col->name, $searchingcolumns);
            });
        }

        // Check if we need to skip some columns.
        $columns = array_filter($columns, function ($col) use ($table) {
            return db_should_replace($table, $col->name);
        });

        // Only search columns that are of type text or char.
        $columns = array_filter($columns, function ($col) {
            return $col->meta_type === 'X' || $col->meta_type === 'C';
        });

        // Skip columns which has 'format' in the name.
        $columns = array_filter($columns, function ($col) {
            return strpos($col->name, 'format') === false;
        });

        // Exclude columns that has max length less than the search string.
        $minlenth = $search->get_min_search_length();
        if (!empty($minlenth)) {
            $columns = array_filter($columns, function ($col) use ($minlenth) {
                return $col->max_length < 0 || $col->max_length >= $minlenth;
            });
        }

        return $columns;
    }

    /**
     * Build searching list
     *
     * @param db_search $search persistent record
     * @param array $tablerowcounts Estimated table row counts, used to estimate the total number of data entires.
     *
     * @return array the estimated total number of data entries to search and the actual columns to search.
     */
    public static function build_searching_list(db_search $search, array $tablerowcounts = []): array {
        global $DB;

        // Build a list of tables and columns to search.
        $searchlist = [];
        $tables = $search->get_all_searchtables();
        foreach ($tables as $table) {
            $tableandcols = explode(':', $table);
            $tablename = $tableandcols[0];
            $columnname = $tableandcols[1] ?? '';

            // Check if the table already exists in the list.
            if (array_key_exists($tablename, $searchlist)) {
                // Skip if the table has already been flagged to search all columns.
                if (in_array(self::ALL_COLUMNS, $searchlist[$tablename])) {
                    continue;
                }

                // Skip if the column already exists in the list for that table.
                if (in_array($columnname, $searchlist[$tablename])) {
                    continue;
                }
            }

            // Add the table to the list.
            if ($columnname == '') {
                // If the column is not specified, search all columns in the table.
                $searchlist[$tablename][] = self::ALL_COLUMNS;
            } else {
                // Add the column to the list.
                $searchlist[$tablename][] = $columnname;
            }
        }

        // If no tables are specified, search all tables and columns.
        if (empty($tables)) {
            $tables = $DB->get_tables();
            // Mark all columns in each table to be searched.
            foreach ($tables as $table) {
                $searchlist[$table] = [self::ALL_COLUMNS];
            }
        }
        // Return the list of tables and actual columns to search.
        $count = 0;
        $actualsearchlist = [];
        foreach ($searchlist as $table => $columns) {
            $actualcolumns = self::get_columns($search, $table, $columns);
            sort($actualcolumns);
            $count += count($actualcolumns) * (($tablerowcounts[$table] ?? 1) ?: 1);
            if (!empty($actualcolumns)) {
                $actualsearchlist[$table] = $actualcolumns;
            }
        }
        ksort($actualsearchlist);
        return [$count, $actualsearchlist];
    }

    /**
     * Estimate row counts for all tables
     *
     * @return array of table row counts with table name as key.
     */
    public static function estimate_table_rows(): array {
        global $CFG, $DB;

        if ($DB->get_dbfamily() === 'mysql') {
            $sql = "SELECT table_name, table_rows
                      FROM information_schema.tables
                     WHERE table_schema = DATABASE()
                       AND table_type = 'BASE TABLE'
                       AND table_name LIKE :prefix";
        } else if ($DB->get_dbfamily() === 'postgres') {
            $sql = "SELECT relname AS table_name, GREATEST(reltuples::BIGINT, 0) AS table_rows
                      FROM pg_class
                     WHERE relkind = 'r'
                       AND relnamespace IN (SELECT oid FROM pg_namespace WHERE nspname = current_schema())
                       AND relname LIKE :prefix";
        } else {
            // Other databases are not currently supported, so use columns as estimate instead of rows.
            return [];
        }

        $params = ['prefix' => $CFG->prefix . '%'];
        $records = $DB->get_records_sql($sql, $params);

        $tablerows = [];
        foreach ($records as $record) {
            $tablename = str_replace($CFG->prefix, '', $record->table_name);
            $tablerows[$tablename] = $record->table_rows;
        }

        return $tablerows;
    }

    /**
     * Find course field in the table.
     *
     * @param string $table The table to search.
     * @return string The course field name.
     */
    private static function find_course_field(string $table): string {
        global $DB;

        if ($table == 'course') {
            return 'id';
        }

        // Potential course field names.
        $coursefields = ['course', 'courseid'];

        $columns = $DB->get_columns($table);
        $coursefield = '';

        foreach ($columns as $column) {
            if (in_array($column->name, $coursefields)) {
                $coursefield = $column->name;
                break;
            }
        }

        return $coursefield;
    }

    /**
     * Builds sql for a search on a table and column.
     *
     * @param db_search $search persistent record.
     * @param string $table The table to search.
     * @param database_column_info $column The column to search.
     * @param int $lastid Only include rows with id greater than this (exclusive lower bound for batching).
     * @param int $maxid If greater than 0, only include rows with id less than or equal to this
     *                    (inclusive upper bound for batching).
     * @return array [$sql, $params]
     */
    private static function build_search_query(
        db_search $search,
        string $table,
        database_column_info $column,
        int $lastid = 0,
        int $maxid = 0
    ): array {
        global $DB;

        // Check if column meta type can be searched.
        if ($column->meta_type !== 'X' && $column->meta_type !== 'C') {
            return ['', []];
        }

        $tablealias = 't';
        $columnname = $DB->get_manager()->generator->getEncQuoted($column->name);
        $coursefield = self::find_course_field($table);
        $wheresql = [];
        $params = [];

        // Special SQL fragments for specific tables.
        static $supportedtablemappings = [
            'course_sections' => ['t.id as id, section', ''],
            'book_chapters' => ['t.bookid as moduleid, t.id as id,', 'LEFT JOIN {book} t2 ON t.bookid = t2.id'],
            'forum_posts' => ['t.id as id,', 'LEFT JOIN {forum_discussions} t2 ON t.discussion = t2.id
                 LEFT JOIN {forum} f ON t2.forum = f.id'],
            'lesson_pages' => ['t.lessonid as moduleid, t.id as id,', 'LEFT JOIN {lesson} t2 ON t.lessonid = t2.id'],
        ];

        $regex = $search->get('regex');
        $prematch = $search->get('prematch');

        // Add base search using like.
        if (!$regex || !empty($prematch)) {
            $searchtext = !$regex ? $search->get('search') : $prematch;
            $wheresql[] = $DB->sql_like("$tablealias." . $columnname, ':search', false);
            $params['search'] = '%' . $DB->sql_like_escape($searchtext) . '%';
        }

        // Add regex search.
        if ($regex) {
            $wheresql[] = "$tablealias." . $columnname . ' ' . $DB->sql_regex() . ' :pattern ';
            $params['pattern'] = $search->get('search');
        }

        // Restrict to an id window, so a single query only ever scans a bounded number of rows.
        if ($lastid > 0 || $maxid > 0) {
            $wheresql[] = "$tablealias.id > :lastid AND $tablealias.id <= :maxid";
            $params['lastid'] = $lastid;
            $params['maxid'] = $maxid;
        }

        // Restrict to the time modified range, where the course time modified is available.
        // As with the report filter, rows without a time modified are not filtered out.
        if (!empty($coursefield) || isset($supportedtablemappings[$table]) || $table == 'course') {
            $timemodifiedfrom = $search->get('timemodifiedfrom');
            $timemodifiedto = $search->get('timemodifiedto');
            if (!empty($timemodifiedfrom)) {
                $wheresql[] = "(COALESCE(c.timemodified, 0) = 0 OR c.timemodified >= :timemodifiedfrom)";
                $params['timemodifiedfrom'] = $timemodifiedfrom;
            }
            if (!empty($timemodifiedto)) {
                $wheresql[] = "(COALESCE(c.timemodified, 0) = 0 OR c.timemodified <= :timemodifiedto)";
                $params['timemodifiedto'] = $timemodifiedto;
            }
        }

        // Build query.
        $wheresql = implode(' AND ', $wheresql);
        if (!empty($coursefield)) {
            // Include course info based on a course ID reference.
            $sql = "SELECT $tablealias.id,
                           $tablealias.$columnname,
                           $tablealias.$coursefield as courseid,
                           c.shortname as courseshortname,
                           c.timemodified as timemodified
                      FROM {" . $table . "} $tablealias
                 LEFT JOIN {course} c ON c.id = $tablealias.$coursefield
                     WHERE $wheresql";
        } else if (isset($supportedtablemappings[$table])) {
            // Inclcde course info based on specially supplied SQL.
            $sql = "SELECT {$supportedtablemappings[$table][0]}
                           $tablealias.$columnname,
                           c.id as courseid,
                           c.shortname as courseshortname,
                           c.timemodified as timemodified
                      FROM {" . $table . "} $tablealias
                 {$supportedtablemappings[$table][1]}
                 LEFT JOIN {course} c ON c.id = t2.course
                     WHERE $wheresql";
        } else if ($timemodifiedcolumn = timemodified_columns::get_column($table)) {
            // Get time modified for the row itself.
            $sql = "SELECT id, $columnname, $timemodifiedcolumn AS timemodified
                      FROM {" . $table . "} $tablealias
                     WHERE $wheresql";
        } else {
            // Time modified will be blank for all other tables.
            $sql = "SELECT id, $columnname FROM {" . $table . "} $tablealias WHERE $wheresql";
        }

        return [$sql, $params];
    }

    /**
     * Get the highest id value in a table, used to bound batched searches.
     *
     * @param string $table The table to check.
     * @return int The maximum id, or 0 if the table is empty.
     */
    private static function get_max_id(string $table): int {
        global $DB;

        $maxid = $DB->get_field_sql("SELECT MAX(id) FROM {" . $table . "}");
        return (int) ($maxid ?: 0);
    }

    /**
     * Perform a search on a table and column.
     *
     * @param db_search $search persistent record.
     * @param string $table The table to search.
     * @param database_column_info $column The column to search.
     * @param resource|null $stream The resource to write the results to. If null, the results are returned.
     * @return array
     */
    public static function search_column(db_search $search, string $table, database_column_info $column, $stream = null): array {
        global $DB;

        $results = [];
        $regex = $search->get('regex');
        $summary = $search->get('summary');

        // If using a regex search make sure the database supports them.
        if ($regex && !$DB->sql_regex_supported()) {
            throw new \moodle_exception(get_string('errorregexnotsupported', 'tool_advancedreplace'));
        }

        // If no stream, return the records in one go. Used by tests and other small-scale callers.
        if (empty($stream)) {
            [$sql, $params] = self::build_search_query($search, $table, $column);
            if (empty($sql)) {
                return $results;
            }

            $limit = $summary ? 1 : 0;
            $records = $DB->get_recordset_sql($sql, $params, 0, $limit);
            if (!$records->valid()) {
                return $results;
            }

            $results[$table][$column->name] = $records;
            return $results;
        }

        $maxid = self::get_max_id($table);
        if ($maxid <= 0) {
            // Table is empty, nothing to search.
            return $results;
        }

        // Output the results in batches of a bounded number of rows. Scanning the whole table in a single
        // query can require the database to detoast/decompress many large column values within
        // one query execution, which can exceed internal memory allocation limits when a table
        // contains heavy data (e.g. large JSON/text blobs). Batching by row count keeps the amount of
        // data any single query needs to handle bounded, regardless of the table/column.
        $count = 0;
        $found = false;
        $linkstring = '';
        $linkfunction = self::find_link_function($table, $column->name);

        $lastid = 0;
        while ($lastid < $maxid) {
            // Find the id of the last row in this batch, so batches hold a bounded number of existing
            // rows and gaps in ids don't cause repeated empty queries.
            $boundary = $DB->get_records_select(
                $table,
                'id > :lastid AND id <= :maxid',
                ['lastid' => $lastid, 'maxid' => $maxid],
                'id ASC',
                'id',
                self::$searchbatchsize - 1,
                1
            );
            $windowmax = $boundary ? (int) array_key_first($boundary) : $maxid;
            [$sql, $params] = self::build_search_query($search, $table, $column, $lastid, $windowmax);
            $lastid = $windowmax;

            if (empty($sql)) {
                break;
            }

            $records = $DB->get_recordset_sql($sql, $params);
            foreach ($records as $record) {
                if ($summary) {
                    $found = true;
                    break;
                }

                if (!empty($linkfunction)) {
                    if ($table == 'question') {
                        // If the question belongs to a course, set the fields to generate a proper link.
                        $question = \question_bank::load_question($record->id);
                        if (
                            ($category = $DB->get_record('question_categories', ['id' => $question->category])) &&
                            ($context = \context::instance_by_id($category->contextid, IGNORE_MISSING)) &&
                            $context->contextlevel === CONTEXT_COURSE
                        ) {
                            $record->courseid = $context->instanceid;
                            $record->courseshortname =
                                $DB->get_field('course', 'shortname', ['id' => $context->instanceid]) ?: '';
                        }
                    }
                    $linkstring = $linkfunction($record);
                }

                // Create an ISO 8601 date string for recording is the CSV.
                if (!empty($record->timemodified)) {
                    $dt = new \DateTime('@' . $record->timemodified); // Unix timestamp, created in UTC.
                    $dt->setTimezone(\core_date::get_user_timezone_object()); // Switch to the user's timezone.
                    $dtstr = $dt->format(DATE_ATOM); // ISO 8601 (e.g. 2026-10-14T13:45:07+11:00).
                } else {
                    $dtstr = '-';
                }

                if (!$regex) {
                    fputcsv($stream, [
                        $table,
                        $column->name,
                        $record->courseid ?? '',
                        $record->courseshortname ?? '',
                        $record->id,
                        $record->{$column->name},
                        '',
                        $linkstring,
                        $dtstr,
                    ], ',', '"', '\\');
                    $count++;
                } else {
                    // Process records to show result for each match.
                    $data = $record->{$column->name};

                    // Perform the regular expression search.
                    $pattern = self::build_regex($search->get('search'), self::DB_REGEX_MODIFIERS);
                    if (preg_match_all($pattern, $data, $matches) === false) {
                        mtrace(get_string('errorregexfailed', 'tool_advancedreplace', (object) [
                            'item' => "$table.{$column->name} id {$record->id}",
                            'error' => self::get_regex_error(),
                        ]));
                    }

                    if (!empty($matches[0])) {
                        foreach ($matches[0] as $match) {
                            fputcsv($stream, [
                                $table,
                                $column->name,
                                $record->courseid ?? '',
                                $record->courseshortname ?? '',
                                $record->id,
                                $match,
                                '',
                                $linkstring,
                                $dtstr,
                            ], ',', '"', '\\');
                            $count++;
                        }
                    }
                }
            }
            $records->close();

            if ($summary && $found) {
                break;
            }
        }

        // Output summary search.
        if ($summary) {
            if ($found) {
                fputcsv($stream, [
                    $table,
                    $column->name,
                ], ',', '"', '\\');
                $results['count'] = 1;
            }
            return $results;
        }

        $results['count'] = $count;
        return $results;
    }

    /**
     * Get column info from column name.
     *
     * @param string $table The table name.
     * @param string $columnname The column name.
     *
     * @return database_column_info|null The column info.
     */
    private static function get_column_info(string $table, string $columnname): ?database_column_info {
        global $DB;

        $columns = $DB->get_columns($table);
        foreach ($columns as $col) {
            if ($col->name == $columnname) {
                return $col;
            }
        }
        return null;
    }

    /**
     * Searches the DB using a persistent record.
     *
     * @param db_search $search persistent record
     * @param string $output path
     * @return void
     */
    public static function search_db(db_search $search, string $output = ''): void {
        $processing = true;

        // Create a shared temp output directory.
        if (!$output) {
            $tempfile = true;
            $dir = make_temp_directory('tool_advancedreplace');
            $output = $dir . '/' . $search->get_temp_filename();
        }

        // Grab log settings, 0 is a valid setting so set false to a sensible default..
        $logduration = get_config('tool_advancedreplace', 'logduration');
        $logduration = $logduration === false ? 30 : $logduration;
        $logoutput = [];

        // Start output.
        $fp = fopen($output, 'w');
        // Show header.
        if (!$search->get('summary')) {
            fputcsv(
                $fp,
                ['table', 'column', 'courseid', 'shortname', 'id', 'match', 'replace', 'link', 'timemodified'],
                ',',
                '"',
                '\\'
            );
        } else {
            fputcsv($fp, ['table', 'column'], ',', '"', '\\');
        }

        // Perform the search.
        $rowcounts = self::estimate_table_rows();
        [$totalrows, $searchlist] = self::build_searching_list($search, $rowcounts);
        $search->mark_started($totalrows);

        // Output the result for each table.
        $rowcount = 0;
        $matches = 0;

        $tablec = 0;
        $columnc = 0;

        foreach ($searchlist as $table => $columns) {
            $tablec++;
            foreach ($columns as $column) {
                $colname = $column->name;
                $colstart = time();

                mtrace("Searching in $table:$colname");
                $columnc++;

                // Show the table and column being searched.
                $search->update_progress_bar("Searching in $table:$colname");

                // Perform the search.
                $results = self::search_column($search, $table, $column, $fp);

                $colend = time();
                $colduration = $colend - $colstart;
                $colmatches = $results['count'] ?? 0;
                $matches += $colmatches;
                $rowcount += $rowcounts[$table] ?? 1;

                // Add logging info.
                if (!empty($colmatches) || $colduration >= $logduration) {
                    $logoutput[] = (object) [
                        'table' => $table,
                        'column' => $colname,
                        'rows' => $rowcounts[$table],
                        'matches' => $colmatches,
                        'time' => $colduration,
                    ];
                }

                // Update status. If this returns false, the record is gone so stop searching.
                if (!$processing = $search->update_status($rowcount, $matches)) {
                    break 2;
                }
            }
        }

        mtrace("Searched in $columnc columns across $tablec tables");
        fclose($fp);

        // Display log output.
        if (!empty($logoutput)) {
            $format = "%-32s %-32s %10s %10s %10s";
            mtrace(sprintf($format, "table", "column", "records", "matches", "time"));
            foreach ($logoutput as $log) {
                mtrace(sprintf($format, $log->table, $log->column, $log->rows, $log->matches, $log->time));
            }
        }

        if ($processing) {
            $search->mark_finished($matches, $output);
            $search->save_pluginfile($output);
        }
        // Remove temp file.
        if (isset($tempfile) && file_exists($output)) {
            @unlink($output);
        }
    }

    /**
     * Return a closure that can be used to create the link from the record.
     *
     * @param string $table   The name of the table being searched.
     * @param string $column  The name of the column being searched.
     * @return \Closure    $urlstring = closure($record).
     */
    public static function find_link_function($table, $column) {
        global $DB;

        $linktypes = [
            'course' => function ($record) {
                $url = new \moodle_url('/course/view.php', ['id' => $record->id]);
                return $url->out();
            },
            'course_section' => function ($record) {
                $url = new \moodle_url('/course/section.php', ['id' => $record->id]);
                return $url->out();
            },
            'question' => function ($record) {
                $url = new \moodle_url(
                    '/question/bank/previewquestion/preview.php',
                    ['id' => $record->id, 'courseid' => $record->courseid ?? SITEID]
                );
                return $url->out(false);
            },
            'forum_post' => function ($record) {
                global $DB;
                $discussionid = $DB->get_field('forum_posts', 'discussion', ['id' => $record->id]);
                if (!empty($discussionid)) {
                    $url = new \moodle_url('/mod/forum/discuss.php', ['d' => $discussionid], 'p' . $record->id);
                } else {
                    $url = new \moodle_url('/mod/forum/post.php', ['edit' => $record->id]);
                }
                return $url->out(false);
            },
        ];

        static $linkmappings = [
            'course:fullname' => 'course',
            'course:shortname' => 'course',
            'course:summary' => 'course',
            'course_sections:name' => 'course_section',
            'course_sections:summary' => 'course_section',
            'question:name' => 'question',
            'question:questiontext' => 'question',
            'forum_posts:subject' => 'forum_post',
            'forum_posts:message' => 'forum_post',
        ];

        static $modulefunctions = null;
        if ($modulefunctions === null) {
            // First time: establish an index of module_name => module_id.
            $modules = $DB->get_records('modules');
            $modulefunctions = [];
            foreach ($modules as $module) {
                $modulefunctions[$module->name] = function ($record) use ($module) {
                    global $DB;
                    $coursemodule = $DB->get_record(
                        'course_modules',
                        ['module' => $module->id, 'instance' => ($record->moduleid ?? $record->id)],
                        'id'
                    );
                    if (empty($coursemodule)) {
                        return null;
                    } else if ($module->name == 'book' && isset($record->moduleid)) {
                            $url = new \moodle_url(
                                "/mod/{$module->name}/view.php",
                                ['id' => $coursemodule->id, 'chapterid' => $record->id]
                            );
                            return $url->out(false);
                    } else if ($module->name == 'lesson'  && isset($record->moduleid)) {
                        $url = new \moodle_url(
                            "/mod/{$module->name}/view.php",
                            ['id' => $coursemodule->id, 'pageid' => $record->id]
                        );
                        return $url->out(false);
                    } else {
                        $url = new \moodle_url("/mod/{$module->name}/view.php", ['id' => $coursemodule->id]);
                        return $url->out();
                    }
                };
            }
        }

        // Consider links from hand-coded table:column combinations.
        if (!empty($linkmappings["{$table}:{$column}"])) {
            $type = $linkmappings["{$table}:{$column}"];
            if (!empty($linktypes[$type])) {
                $linkfunction = $linktypes[$type];
                return $linkfunction;
            }
        }

        static $moduelmappings = [
            'book_chapters' => 'book',
            'lesson_pages' => 'lesson',
        ];

        // Consider links based on the table name being a module.
        if (isset($modulefunctions[$table])) {
            return $modulefunctions[$table];
        } else if (isset($moduelmappings[$table]) && isset($modulefunctions[$moduelmappings[$table]])) {
            return $modulefunctions[$moduelmappings[$table]];
        }

        return null;
    }

    /**
     * Replace all text in a table and column.
     *
     * @param int $rownum Row number in CSV.
     * @param string $table The table to search.
     * @param string $columnname The column to search.
     * @param string $search The text to search for.
     * @param string $replace The text to replace with.
     * @param int $id The id of the record to restrict the search.
     * @param array $rowcounts The count/outcome for each row.
     * @param replace_error_handler $errorhandler
     */
    public static function replace_text_in_a_record(
        int $rownum,
        string $table,
        string $columnname,
        string $search,
        string $replace,
        int $id,
        &$rowcounts,
        replace_error_handler $errorhandler
    ) {
        global $DB;

        if (!$DB->get_manager()->table_exists($table)) {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $table, $columnname, $id,
                get_string('errorreplacinginvalidtable', 'tool_advancedreplace')]);
            return;
        }

        $column = self::get_column_info($table, $columnname);
        if ($column === null) {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $table, $columnname, $id,
                get_string('errorreplacinginvalidcolumn', 'tool_advancedreplace')]);
            return;
        }

        // Enclose the column name by the proper quotes if it's a reserved word.
        $columnname = $DB->get_manager()->generator->getEncQuoted($column->name);

        $record = $DB->get_record($table, ['id' => $id], $columnname);

        if (!$record) {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $table, $columnname, $id,
                get_string('errorreplacingstringnorecord', 'tool_advancedreplace')]);
            return;
        }

        // Searches containing line breaks are matched ignoring line ending differences, so every variant is replaced.
        $newstring = self::replace_ignoring_line_endings($record->$columnname, $search, $replace);
        if ($newstring === null && strpos($record->$columnname, $search) !== false) {
            $newstring = str_replace($search, $replace, $record->$columnname);
        }

        if ($newstring !== null) {
            $DB->set_field($table, $columnname, $newstring, ['id' => $id]) ? $rowcounts['success']++ : $rowcounts['error']++;
        } else if (
            strpos($record->$columnname, $replace) !== false
                || self::replace_ignoring_line_endings($record->$columnname, $replace, $replace) !== null
        ) {
            $rowcounts['replacematch']++;
        } else {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $table, $columnname, $id,
                get_string('errorreplacingstring', 'tool_advancedreplace')]);
        }
    }

    /**
     * Replace a string in a value, treating CRLF, CR and LF in the search string as equivalent.
     *
     * The csv import reader converts all line endings to LF, so the search string may differ from the stored
     * value only by its line endings. Every occurrence is replaced. Where the matched text differs from the
     * search string in its line endings, the line endings in the replacement are converted to those of the
     * matched text.
     *
     * @param string $subject The stored value.
     * @param string $search The search string.
     * @param string $replace The replacement string.
     * @return string|null The new value, or null if the search string was not found.
     */
    public static function replace_ignoring_line_endings(string $subject, string $search, string $replace): ?string {
        $parts = preg_split('/\r\n|\r|\n/', $search);
        if (count($parts) < 2) {
            return null;
        }
        $eol = '(\r\n|\r|\n)';
        $pattern = '/' . implode($eol, array_map(fn($part) => preg_quote($part, '/'), $parts)) . '/';

        $found = false;
        $result = preg_replace_callback($pattern, function ($matches) use ($search, $replace, &$found) {
            $found = true;
            if ($matches[0] === $search) {
                return $replace;
            }
            return preg_replace('/\r\n|\r|\n/', $matches[1], $replace);
        }, $subject);

        return $found ? $result : null;
    }

    /**
     * Read the last line of a file.
     * @param string $filename Name of file to be read.
     * @return string $lastline The last line of the file.
     * @return int $linecount The number of lines in the file.
     */
    public static function read_last_line(string $filename) {
        $lastline = '';
        $linecount = 0;
        if (file_exists($filename)) {
            $file = fopen($filename, 'r');
            $linecount = 0;

            while (false != ($buffer = fgets($file))) {
                $linecount++;
                $lastline = $buffer;
            }
            fclose($file);
        }
        return [$lastline, $linecount];
    }

    /**
     * Takes csv data and replaces all matching strings within the DB
     * @param string $data CSV data to be read.
     * @param progress_bar $progress a progress bar.
     * @param string $type type of replace db || files.
     */
    public static function handle_replace_csv(string $data, progress_bar $progress, string $type = 'db') {
        // Load the CSV content.
        $iid = csv_import_reader::get_new_iid('tool_advancedreplace');
        $csvimport = new csv_import_reader($iid, 'tool_advancedreplace');
        $contentcount = $csvimport->load_csv_content($data, 'utf-8', 'comma');

        if ($contentcount === false) {
            if (CLI_SCRIPT) {
                cli_error(get_string('errorinvalidfile', 'tool_advancedreplace'));
            } else {
                throw new \moodle_exception(get_string('errorinvalidfile', 'tool_advancedreplace'));
            }
        }

        // Read the header.
        $header = $csvimport->get_columns();
        if (empty($header)) {
            if (CLI_SCRIPT) {
                cli_error(get_string('errorinvalidfile', 'tool_advancedreplace'));
            } else {
                throw new \moodle_exception(get_string('errorinvalidfile', 'tool_advancedreplace'));
            }
        }

        // Check if all required columns are present, and show which ones are missing.
        if ($type == 'db') {
            $requiredcolumns = ['table', 'column', 'id', 'match', 'replace'];
            // Column indexes.
            $tableindex = array_search('table', $header);
            $columnindex = array_search('column', $header);
            $idindex = array_search('id', $header);
            $matchindex = array_search('match', $header);
            $replaceindex = array_search('replace', $header);
        } else if ($type == 'files') {
            $requiredcolumns = ['contextid', 'component', 'filearea', 'itemid', 'filepath',
                'filename', 'replace', 'match', 'mimetype', 'internal'];
            // Column indexes.
            $contextidindex = array_search('contextid', $header);
            $componentindex = array_search('component', $header);
            $fileareaindex = array_search('filearea', $header);
            $itemidindex = array_search('itemid', $header);
            $filepathindex = array_search('filepath', $header);
            $filenameindex = array_search('filename', $header);
            $matchindex = array_search('match', $header);
            $replaceindex = array_search('replace', $header);
            $mimeindex = array_search('mimetype', $header);
            $internalindex = array_search('internal', $header);
        }

        $missingcolumns = array_diff($requiredcolumns, $header);

        if (!empty($missingcolumns)) {
            if (CLI_SCRIPT) {
                cli_error(get_string('errormissingfields', 'tool_advancedreplace', implode(', ', $missingcolumns)));
            } else {
                throw new \moodle_exception(get_string(
                    'errormissingfields',
                    'tool_advancedreplace',
                    implode(', ', $missingcolumns)
                ));
            }
        }

        // Error handler, which will output a table of errors.
        $errorhandler = new replace_error_handler();
        $errorhandler->set_type($type);

        // Read the data and replace the strings.
        $csvimport->init();
        $rowcounts = [
            'success' => 0,
            'skipped' => 0,
            'error' => 0,
            'replacematch' => 0,
        ];

        $replacements = [];
        $completed = false;
        try {
            // Start at 1 since we've already read the header.
            $rownum = 1;
            while ($record = $csvimport->next()) {
                $rownum++;
                if (empty($record[$replaceindex])) {
                    // Skip if 'replace' is empty.
                    $rowcounts['skipped']++;
                } else if ($type == 'db' && !ctype_digit((string) $record[$idindex])) {
                    $rowcounts['error']++;
                    $errorhandler->add([$rownum, $record[$tableindex], $record[$columnindex], $record[$idindex],
                        get_string('errorreplacinginvalidid', 'tool_advancedreplace')]);
                } else if ($type == 'db') {
                    // Replace the string.
                    self::replace_text_in_a_record(
                        $rownum,
                        $record[$tableindex],
                        $record[$columnindex],
                        $record[$matchindex],
                        $record[$replaceindex],
                        (int) $record[$idindex],
                        $rowcounts,
                        $errorhandler
                    );
                    $replacements[] = [
                        'match' => $record[$matchindex],
                        'replace' => $record[$replaceindex],
                        'table' => $record[$tableindex],
                        'column' => $record[$columnindex],
                    ];
                } else if ($type == 'files') {
                    $filerecord = [
                        'contextid' => $record[$contextidindex],
                        'component' => $record[$componentindex],
                        'filearea' => $record[$fileareaindex],
                        'itemid' => $record[$itemidindex],
                        'filepath' => $record[$filepathindex],
                        'filename' => $record[$filenameindex],
                        'mimetype' => $record[$mimeindex],
                    ];

                    self::replace_text_in_file(
                        $rownum,
                        $filerecord,
                        $record[$matchindex],
                        $record[$replaceindex],
                        $record[$internalindex],
                        $rowcounts,
                        $errorhandler
                    );
                    $replacements[] = [
                        'match' => $record[$matchindex],
                        'replace' => $record[$replaceindex],
                        'filepath' => $record[$filepathindex],
                        'filename' => $record[$filenameindex],
                    ];
                }
                // Update the progress bar.
                $progress->update_full(
                    100 * $rownum / $contentcount,
                    $rowcounts['success'] . " Replaced, " . $rowcounts['skipped'] . " Skipped, "
                        . $rowcounts['replacematch'] . " Already replaced, " . $rowcounts['error'] . " Errors."
                );
            }
            $completed = true;
        } finally {
            // Record the outcome in the logs, even if processing was interrupted part way through.
            \tool_advancedreplace\event\replace_executed::create([
                'other' => [
                    'type' => $type,
                    'rows' => $rownum - 1,
                    'success' => $rowcounts['success'],
                    'skipped' => $rowcounts['skipped'],
                    'replacematch' => $rowcounts['replacematch'],
                    'error' => $rowcounts['error'],
                    'completed' => $completed,
                    'replacements' => $replacements,
                ],
            ])->trigger();
        }
        $csvimport->cleanup();
        $csvimport->close();
        $errorhandler->finish();
    }

    /**
     * Returns the file content of the replace csv. Required for confirmation.
     * This should mimic handling in moodleform get_file_content()
     * @param int $draftid
     * @return string
     */
    public static function get_replace_csv_content(int $draftid): string {
        global $USER;

        $fs = get_file_storage();
        $context = \context_user::instance($USER->id);
        if (!$files = $fs->get_area_files($context->id, 'user', 'draft', $draftid, 'id DESC', false)) {
            return '';
        }
        $file = reset($files);
        return $file->get_content();
    }

    /**
     * Replace a string in a file stored in Moodle's file storage. Supports both normal files and files inside zip archives.
     *
     * @param int $rownum Row number in CSV.
     * @param array $filerecord File record
     * @param string $match The string to search for in the file's contents.
     * @param string $replace The string to replace the matched string with.
     * @param string $internal The name of the internal file to modify (only used for zip files).
     * @param array $rowcounts The count/outcome for each row.
     * @param replace_error_handler $errorhandler
     */
    public static function replace_text_in_file(
        int $rownum,
        array $filerecord,
        string $match,
        string $replace,
        string $internal,
        array &$rowcounts,
        replace_error_handler $errorhandler
    ) {
        $fs = get_file_storage();
        $file = $fs->get_file(
            $filerecord['contextid'],
            $filerecord['component'],
            $filerecord['filearea'],
            $filerecord['itemid'],
            $filerecord['filepath'],
            $filerecord['filename']
        );

        if (!$file) {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $filerecord['component'], $filerecord['filearea'], $filerecord['filename'],
                get_string('errorreplacingfilenotfound', 'tool_advancedreplace')]);
            return;
        }

        // Specify tmp filename to avoid unique constraint conflict.
        $filerecord['filename'] = time();

        if ($filerecord['mimetype'] == 'application/zip' || $filerecord['mimetype'] == 'application/zip.h5p') {
            if ($newzip = self::replace_text_in_zip($rownum, $file, $match, $replace, $internal, $rowcounts, $errorhandler)) {
                $newfile = $fs->create_file_from_pathname($filerecord, $newzip);
            } else {
                return;
            }

            unlink($newzip);
        } else {
            $content = $file->get_content();
            $newcontent = str_replace($match, $replace, $content);

            // New and old content are the same, we assume this replace has already been run.
            if ($newcontent == $content) {
                $rowcounts['replacematch']++;
                return;
            }
            $newfile = $fs->create_file_from_string($filerecord, $newcontent);
        }
        if ($newfile) {
            $file->replace_file_with($newfile);
            $newfile->delete();
            $rowcounts['success']++;
        } else {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $filerecord['component'], $filerecord['filearea'], $file->get_filename(),
                get_string('errorreplacingfile', 'tool_advancedreplace')]);
        }
    }

    /**
     * Extracts a file by name from a zip archive, replaces a string, and updates the zip file.
     *
     * @param int $rownum Row number in CSV.
     * @param \stored_file $zipfile    Name of the file to extract and modify inside the zip.
     * @param string $searchstring  The string to search for in the file's contents.
     * @param string $replacestring The string to replace the search string with.
     * @param string $internalfilename The file name of the internal file to be modified.
     * @param array $rowcounts The count/outcome for each row.
     * @param replace_error_handler $errorhandler
     */
    public static function replace_text_in_zip(
        int $rownum,
        \stored_file $zipfile,
        string $searchstring,
        string $replacestring,
        string $internalfilename,
        array &$rowcounts,
        replace_error_handler $errorhandler
    ) {

        // Create a temporary file path for working with the ZIP file.
        $tempzip = make_request_directory() . '/' . $zipfile->get_filename();
        $zipfile->copy_content_to($tempzip);

        // Open and modify the ZIP file.
        $zip = new \ZipArchive();
        if ($zip->open($tempzip) !== true) {
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $zipfile->get_component(), $zipfile->get_filearea(), $internalfilename,
                get_string('errorreplacingopenzip', 'tool_advancedreplace')]);
            return false;
        }

        // Check if the target file exists in the zip.
        $fileindex = $zip->locateName($internalfilename);
        if ($fileindex === false) {
            $zip->close();
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $zipfile->get_component(), $zipfile->get_filearea(), $internalfilename,
                get_string('errorreplacingfilenotfoundzip', 'tool_advancedreplace')]);
            return false;
        }

        // Extract the target file's content.
        $filecontent = $zip->getFromIndex($fileindex);
        if ($filecontent === false) {
            $zip->close();
            $rowcounts['error']++;
            $errorhandler->add([$rownum, $zipfile->get_component(), $zipfile->get_filearea(), $internalfilename,
                get_string('errorreplacingcontentzip', 'tool_advancedreplace')]);
            return false;
        }

        // Replace the string in the file's contents.
        $modifiedcontents = str_replace($searchstring, $replacestring, $filecontent);

        if ($modifiedcontents == $filecontent) {
            $zip->close();
            $rowcounts['replacematch']++;
            return false;
        }

        // Delete the old file and add the modified file back to the ZIP.
        $zip->deleteName($internalfilename);
        $zip->addFromString($internalfilename, $modifiedcontents);
        $zip->close();

        return $tempzip;
    }
}
