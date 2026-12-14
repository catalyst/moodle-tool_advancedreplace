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

/**
 * Table to display history of searches in files.
 *
 * @package    tool_advancedreplace
 * @copyright  2024 Catalyst IT Australia Pty Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class files_table extends search_table {
    /**
     * Identifies the class used to interact with the database table.
     *
     * @var string
     */
    protected $dbclass = \tool_advancedreplace\files::class;

    /**
     * Part of the url used to interact with these searches.
     *
     * @var string
     */
    protected $urlfragment = 'files.php';

    /** Columns to be displayed. */
    const COLUMNS = [
        'progress',
        'matches',
        'name',
        'userid',
        'search',
        'timemodified',
        'duration',
        'actions',
    ];

    /** Columns to be displayed as options. */
    const OPTIONS = [
        'components',
        'skipcomponents',
        'mimetypes',
        'skipmimetypes',
        'filenames',
        'skipfilenames',
        'skipareas',
        'openzips',
        'zipfilenames',
        'skipzipfilenames',
    ];

    /**
     * Returns the URL to the report view for a file search result.
     *
     * @param \stdClass $record
     * @return \moodle_url|null
     */
    protected function get_report_url(\stdClass $record): ?\moodle_url {
        return new \moodle_url('/admin/tool/advancedreplace/files_report.php', ['id' => $record->id]);
    }

    /**
     * Aliases the pattern field as "search", so this table can share col_search() with the db search table.
     *
     * @return string fields SQL.
     */
    protected function get_fields_sql(): string {
        return parent::get_fields_sql() . ', pattern AS search';
    }

    /** @var string[] Text columns matched by the text filter. */
    protected $filtercolumns = ['name', 'pattern'];

    /**
     * Gets the where SQL.
     * @return string where SQL.
     */
    protected function get_where_sql(): string {
        return 'shardnum IS NULL';
    }
}
