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

/**
 * Advanced search and replace strings throughout all texts in the whole database
 *
 * @package    tool_advancedreplace
 * @copyright  2024 Catalyst IT Australia Pty Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$url = new moodle_url('/admin/tool/advancedreplace/db_search.php');
$PAGE->set_url($url);

admin_externalpage_setup('tool_advancedreplace_search');
require_admin();

$id = optional_param('id', null, PARAM_INT);
$delete = optional_param('delete', null, PARAM_INT);
$copy = optional_param('copy', null, PARAM_INT);
$requeue = optional_param('requeue', null, PARAM_INT);

if (isset($copy)) {
    $id = 0;
}

if (isset($delete)) {
    require_sesskey();
    $search = new \tool_advancedreplace\db_search($delete);
    $event = $search->create_event('deleted');
    $search->delete();
    $event->trigger();
    \core\notification::success(get_string('searchdeleted', 'tool_advancedreplace'));
    redirect($url);
}

if (isset($requeue)) {
    require_sesskey();
    $search = new \tool_advancedreplace\db_search($requeue);
    if (!$search->get('id')) {
        throw new \moodle_exception('invalidrecordid');
    }
    if (!$search->is_finished()) {
        throw new \moodle_exception('errornotfinished', 'tool_advancedreplace');
    }
    $search->reset_and_requeue();
    $search->create_event('requeued')->trigger();
    \core\notification::success(get_string('searchrequeued', 'tool_advancedreplace'));
    redirect(new moodle_url('/admin/tool/advancedreplace/db_search_report.php', ['id' => $requeue]));
}

if (isset($id)) {
    $newurl = new moodle_url('/admin/tool/advancedreplace/db_search.php');
    $newurl->param('id', $id);

    $customdata = [
        'persistent' => null,
        'userid' => $USER->id,
    ];
    $form = new \tool_advancedreplace\form\search($newurl->out(false), $customdata);
    if ($form->is_cancelled()) {
        redirect($url);
    } else if ($data = $form->get_data()) {
        if (empty($data->id)) {
            $search = new \tool_advancedreplace\db_search(0, $data);
            $search->create();
            $search->create_event('created')->trigger();
            $search->queue_task();

            \core\notification::success(get_string('searchqueued', 'tool_advancedreplace'));
            redirect($url);
        } else {
            // This should never modify an existing search.
            redirect($url);
        }
    } else {
        // Display form.
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('searchpageheader', 'tool_advancedreplace'));
        if (isset($copy)) {
            // Load the original data without setting the persistent.
            $search = new \tool_advancedreplace\db_search($copy);
            $data = $search->copy_data();
            $form->set_data($data);
            echo $OUTPUT->notification(get_string('searchcopy', 'tool_advancedreplace'), core\output\notification::NOTIFY_SUCCESS);
        }
        echo $OUTPUT->notification(get_string('excludedtables', 'tool_advancedreplace'), core\output\notification::NOTIFY_INFO);
        $form->display();
    }
} else {
    // Display search table.
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('searchpageheader', 'tool_advancedreplace'));

    $newurl = new \moodle_url($url, ['id' => 0]);
    $newbutton = new \single_button($newurl, get_string('newsearch', 'tool_advancedreplace'), 'GET');

    $replaceurl = new moodle_url('/admin/tool/advancedreplace/db_replace.php');
    $replacebutton = new \single_button($replaceurl, get_string('newreplace', 'tool_advancedreplace'), 'GET');

    $buttons = $OUTPUT->render($newbutton) . $OUTPUT->render($replacebutton);

    $filter = optional_param('filter', '', PARAM_TEXT);
    $table = new \tool_advancedreplace\search_table('tool_advancedreplace_db_search');
    $table->set_filter($filter);
    echo \tool_advancedreplace\search_table::render_filter_form($url, $filter, $buttons);
    $table->define_baseurl(new \moodle_url($url, $filter !== '' ? ['filter' => $filter] : []));
    $table->make_columns();
    $table->out(40, false);
}

echo $OUTPUT->footer();
