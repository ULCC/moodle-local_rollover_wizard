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
 * This file contains helper functions for the Moodle Rollover Wizard.
 *
 * Provides functionalities related to the course rollover process, including verification,
 * data manipulation, and progress tracking. This file utilizes existing Moodle libraries
 * for course management, block handling, and backup/restore operations.
 *
 * @package    local_rollover_wizard
 * @copyright  2024 Cosector Development <dev@cosector.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

define('ROLLOVER_WIZARD_SUCCESS', 'Successful');
define('ROLLOVER_WIZARD_UNSUCCESS', 'Unsuccessful');
define('ROLLOVER_WIZARD_CANCELLED', 'Cancelled');
define('ROLLOVER_WIZARD_NOTSTARTED', 'Not-started');
define('ROLLOVER_WIZARD_INPROGRESS', 'In-progress');
define('ROLLOVER_WIZARD_PARTLYSUCCESS', 'Partly-Successful');

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/lib/blocklib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');


/**
 * Extends the navigation for a course during the rollover wizard.
 *
 * This function is likely called by the rollover wizard process to modify
 * the course navigation structure.
 *
 * @param navigation_node $navigation The navigation node object.
 * @param stdClass $course The course object.
 * @param stdClass $context The context object.
 * @return void
 */
function local_rollover_wizard_extend_navigation_course(navigation_node $navigation, $course, $context) {
    global $PAGE, $CFG;

    if (has_capability('local/rollover_wizard:edit', $context)) {
        $sessiondata = [];
        if (isset($_SESSION['local_rollover_wizard'])) {
            foreach ($_SESSION['local_rollover_wizard'] as $key => $object) {
                if (is_array($object)) {
                    $targetcourse = $object['target_course'];
                    if ($targetcourse->id == $course->id) {
                        unset($_SESSION['local_rollover_wizard'][$key]);
                        break;
                    }
                }
            }
        }
        $sessiondata['target_course'] = $course;
        $sessiondata['source_course'] = null;
        $sessiondata['selected_activity'] = null;
        $sessiondata['mode'] = null;
        $sessiondata['import_course_setting'] = false;
        $key = time();
        $_SESSION['local_rollover_wizard'][$key] = $sessiondata;
        $_SESSION['local_rollover_wizard']['key'] = $key;
        $PAGE->requires->js(new moodle_url($CFG->wwwroot . '/local/rollover_wizard/script/app.js'));
        $PAGE->requires->css(new moodle_url($CFG->wwwroot . '/local/rollover_wizard/script/app.css'));
        $navigation->add(
            get_string(
                'importcourse',
                'local_rollover_wizard'
            ),
            '#',
            navigation_node::TYPE_SETTING,
            null,
            'rolloverwizard',
            null
        );
    }

}

/**
 * Verifies a course during the rollover wizard process.
 *
 * Checks for potential issues or conflicts during the course rollover.
 *
 * @param int $sourcecourseid The ID of the source course.
 * @param int $targetcourseid The ID of the target course.
 * @param bool $fullwarning Whether to return full warning messages or just a count.
 * @param string $mode The rollover mode (e.g., 'reverse').
 * @return string A warning message or an empty string if no issues found.
 */
function local_rollover_wizard_verify_course($sourcecourseid, $targetcourseid, $fullwarning = true, $mode = 'reverse') {
    global $DB, $CFG, $USER;
    $setting = get_config('local_rollover_wizard');
    $excludedactivitytypes = (empty(trim($setting->activities_notberolled)) ? [] : explode(',', $setting->activities_notberolled));
    $excludedactivitytypes = array_map('trim', $excludedactivitytypes);

    $warnings = '';
    $warningcount = 0;
    $sql = "
    SELECT l1.targetcourseid, l1.timecreated, l1.userid
    FROM {local_rollover_wizard_log} l1
    INNER JOIN (
        SELECT targetcourseid, MAX(timecreated) AS maxtime
        FROM {local_rollover_wizard_log}
        WHERE status IN('Successful', 'Partly-Successful')
        GROUP BY targetcourseid
    ) l2 ON l1.targetcourseid = l2.targetcourseid AND l1.timecreated = l2.maxtime
    WHERE l1.status IN('Successful', 'Partly-Successful')";
    $rolledovertargetcourses = $DB->get_records_sql($sql);
    $rolledovertargetcoursekeys = array_keys($rolledovertargetcourses);

    if (in_array($targetcourseid, $rolledovertargetcoursekeys)) {
        $userid = $rolledovertargetcourses[$targetcourseid]->userid;
        $user = $DB->get_record('user', ['id' => $userid]);
        $warnings = 'This course had content imported on ' .
            userdate($rolledovertargetcourses[$targetcourseid]->timecreated, '%d-%m-%y') .
            " by " . fullname($user);
        $warningcount++;
    }
    if ($fullwarning) {
        $sourcecourseactivities = course_modinfo::get_array_of_activities($DB->get_record('course', ['id' => $sourcecourseid]));
        $targetcourseactivities = course_modinfo::get_array_of_activities($DB->get_record('course', ['id' => $targetcourseid]));

        $sourcecourseactivities = array_filter($sourcecourseactivities, static function ($element) {
            return $element->mod != 'forum';
        }); // Forum added by default in all courses.
        $targetcourseactivities = array_filter($targetcourseactivities, static function ($element) {
            return $element->mod != 'forum';
        }); // Forum added by default in all courses.

        $sourcecourseactivitynames = array_column($sourcecourseactivities, 'name');
        $targetcourseactivitynames = array_column($targetcourseactivities, 'name');
        $duplicatenames = null;
        $diffs = null;

        $duplicatenames = array_intersect($targetcourseactivitynames, $sourcecourseactivitynames);
        $diffs = array_diff($sourcecourseactivitynames, $targetcourseactivitynames);
        if (!empty($duplicatenames) || !empty($diffs)) {
            $warnings .= (empty($warnings) ? '' : '<br>') . 'Content exists in target course';
            $warningcount++;
        }
        $diffs = null;

        $diffs = array_diff(array_column($targetcourseactivities, 'mod'), $excludedactivitytypes);
        if (empty($diffs)) {
            $warnings .= (empty($warnings) ? '' : '<br>') . 'The source course is blank';
            $warningcount++;
        }

        $sourceformat = course_get_format($sourcecourseid);
        $targetformat = course_get_format($targetcourseid);
        if ($sourceformat->get_format() != $targetformat->get_format()) {
            $warnings .= (empty($warnings) ? '' : '<br>') . 'The course-format is different in source and target courses';
            $warningcount++;
        }
    }

    $targetcourse = $DB->get_record('course', ['id' => $targetcourseid]);
    $coursetext = "";
    if ($warningcount > 0) {
        $coursetext = "<b>" . $targetcourse->fullname . "</b> : <br> ";
        $warnings = "<div class='rollover-warning-courseid-" . $targetcourseid . "'> $coursetext $warnings </div>";
    } else {
        $warnings = "&nbsp;";
    }
    return $warnings;
}

/**
 * Executes the rollover wizard process.
 *
 * This function initiates the course rollover process based on the specified mode.
 *
 * @param int $mode The rollover mode (default is 1).
 * @return void
 */
function local_rollover_wizard_executerollover($mode = 1, $taskid = 0) {
    global $CFG, $USER, $DB;
    require_once($CFG->dirroot . '/course/modlib.php');
    require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
    require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
    require_once($CFG->libdir . '/filelib.php');

    $setting = get_config('local_rollover_wizard');
    $excludedactivitytypes = [];
    if (!empty($setting->activities_notberolled)) {
        $excludedactivitytypes = array_map('trim', explode(',', $setting->activities_notberolled));
        $excludedactivitytypes = array_values(array_filter($excludedactivitytypes));
    }
    $rolloverqueues = [];

    if (!empty($taskid)) {
        $rolloverqueue = $DB->get_record(
            'local_rollover_wizard_log',
            [
                'taskid' => $taskid,
                'status' => ROLLOVER_WIZARD_NOTSTARTED,
            ]
        );
        $rolloverqueues[] = $rolloverqueue;
    } else {
        $rolloverqueues = $DB->get_records(
            'local_rollover_wizard_log',
            [
                'instantexecute' => 0,
                'status' => ROLLOVER_WIZARD_NOTSTARTED,
            ]
        );
        if (empty($rolloverqueues)) {
            $rolloverqueues = $DB->get_records(
                'local_rollover_wizard_log',
                [
                    'instantexecute' => 1,
                    'status' => ROLLOVER_WIZARD_NOTSTARTED,
                ]
            );
        }
    }
    $enabled = get_config("local_rollover_wizard", "update_internal_link");
    foreach ($rolloverqueues as $rolloverqueue) {
        $countquiz = 0;
        $rolloverqueue = $DB->get_record('local_rollover_wizard_log', ['id' => $rolloverqueue->id]);
        $params = [
            "id" => $rolloverqueue->sourcecourseid,
        ];
        $course = $DB->get_record("course", $params, "*", MUST_EXIST);

        mtrace('Content Rollover Wizard Taskid: ' . $rolloverqueue->taskid . ' Started.');

        $sourcecourseid = $rolloverqueue->sourcecourseid;
        $targetcourseid = $rolloverqueue->targetcourseid;
        $useridrollover = $rolloverqueue->userid;
        if (!empty($rolloverqueue->cmids)) {
            if ($rolloverqueue->status != ROLLOVER_WIZARD_NOTSTARTED) {
                continue;
            }

            mtrace('TaskID ' . $rolloverqueue->taskid . ' Started.');

            $note = '';
            $rolledovercmids = '';
            $includedsections = [];
            $originalsections = [];
            $checksections = false;
            $rolloverqueue->status = ROLLOVER_WIZARD_INPROGRESS;
            $DB->update_record('local_rollover_wizard_log', $rolloverqueue);

            $cmids = json_decode($rolloverqueue->cmids);
            mtrace("--- Modules to rollover ---");
            $modulelist = [];
            foreach ($cmids as $cmid) {
                $cm = get_coursemodule_from_id('', $cmid);
                if ($cm) {
                    $modulelist[] = "{$cm->modname}:{$cm->id} (instance {$cm->instance})";
                    if ($cm->modname === 'quiz') {
                        $countquiz = 1;
                    }
                } else {
                    $modulelist[] = "cmid:{$cmid} (not found)";
                }
            }
            mtrace("  CMIDs: " . implode(', ', $modulelist));
            mtrace("--- End module list ---");

            // 1. Proccess activity section to target course.
            try {
                // Create backup controller.
                $bc = new backup_controller(
                    backup::TYPE_1COURSE,
                    $sourcecourseid,
                    backup::FORMAT_MOODLE,
                    backup::INTERACTIVE_NO,
                    backup::MODE_IMPORT,
                    $useridrollover
                );
                $plan = $bc->get_plan();

                // Apply the user's content selection to the backup plan.
                // The plan is built in the controller constructor, but each task is
                // built at execution time, so setting values here is enough.
                // A null selectedsections means the record predates selection support,
                // in which case the previous behaviour (import everything) is kept.
                $selectedcmids = array_values(array_filter($cmids, 'is_numeric'));
                $hasselection = ($rolloverqueue->selectedsections !== null);
                $selectedsections = $hasselection ? (json_decode($rolloverqueue->selectedsections) ?: []) : null;

                // Exclude every activity that was not selected, plus all blocked activity types.
                $sql = "SELECT cm.id, m.name AS modname
                          FROM {course_modules} cm
                          JOIN {modules} m ON m.id = cm.module
                         WHERE cm.course = :courseid
                           AND cm.deletioninprogress = 0";
                $courseactivities = $DB->get_records_sql($sql, ['courseid' => $sourcecourseid]);
                foreach ($courseactivities as $activity) {
                    $blocked = in_array($activity->modname, $excludedactivitytypes, true);
                    $notselected = $hasselection && !in_array($activity->id, $selectedcmids);
                    if ($blocked || $notselected) {
                        $settingname = $activity->modname . '_' . $activity->id . '_included';
                        if ($plan->setting_exists($settingname)) {
                            $plan->get_setting($settingname)->set_value(0);
                            mtrace("Disabled setting: " . $settingname);
                        }
                    }
                }

                // Exclude every section that was not selected.
                // Section settings are keyed by course_sections.id, not by section number.
                if ($hasselection) {
                    $sourcesections = $DB->get_records('course_sections', ['course' => $sourcecourseid]);
                    foreach ($sourcesections as $sourcesection) {
                        if (!in_array($sourcesection->section, $selectedsections)) {
                            $settingname = 'section_' . $sourcesection->id . '_included';
                            if ($plan->setting_exists($settingname)) {
                                $plan->get_setting($settingname)->set_value(0);
                                mtrace("Disabled setting: " . $settingname);
                            }
                        }
                    }
                }

                // Groups are never part of the wizard selection.
                if ($plan->setting_exists('groups')) {
                    $plan->get_setting('groups')->set_value(0);
                    mtrace("Disabled setting: groups");
                }

                // Only import the question bank when a quiz is part of the selection.
                if ($countquiz === 0 && $plan->setting_exists('questionbank')) {
                    $plan->get_setting('questionbank')->set_value(0);
                    mtrace("Disabled setting: questionbank");
                }
                // Run plan backup.
                $bc->execute_plan();
                $backupid = $bc->get_backupid();
                $bc->destroy();

                // Log source modules before restore.
                mtrace("--- Source modules before restore ---");
                $sourcemods = $DB->get_records('course_modules', ['course' => $sourcecourseid], 'id ASC');
                foreach ($sourcemods as $sm) {
                    $modname = $DB->get_field('modules', 'name', ['id' => $sm->module]);
                    mtrace("  Source CM:{$sm->id} mod={$modname} instance={$sm->instance} section={$sm->section}");
                }
                mtrace("--- End source modules ---");

                // Log target modules before restore.
                mtrace("--- Target modules before restore ---");
                $targetmodsbefore = $DB->get_records('course_modules', ['course' => $targetcourseid], 'id ASC');
                foreach ($targetmodsbefore as $tm) {
                    $modname = $DB->get_field('modules', 'name', ['id' => $tm->module]);
                    mtrace("  Target CM:{$tm->id} mod={$modname} instance={$tm->instance} section={$tm->section}");
                }
                mtrace("--- End target modules before restore ---");

                // Create restore controller.
                $rc = new restore_controller(
                    $backupid,
                    $targetcourseid,
                    backup::INTERACTIVE_NO,
                    backup::MODE_IMPORT,
                    $useridrollover,
                    backup::TARGET_CURRENT_ADDING
                );
                $settings = $rc->get_plan()->get_settings();
                foreach ($settings as $setting) {
                    $settingname = $setting->get_name();
                    mtrace("Restore : " . $settingname);
                }
                $rc->execute_precheck();
                $rc->execute_plan();
                $rc->destroy();

                // Log target modules after restore (newly created ones).
                mtrace("--- Target modules after restore ---");
                $targetmodsafter = $DB->get_records('course_modules', ['course' => $targetcourseid], 'id ASC');
                $newmods = [];
                foreach ($targetmodsafter as $tm) {
                    $wasbefore = false;
                    foreach ($targetmodsbefore as $tmb) {
                        if ($tm->id == $tmb->id) {
                            $wasbefore = true;
                            break;
                        }
                    }
                    $modname = $DB->get_field('modules', 'name', ['id' => $tm->module]);
                    $status = $wasbefore ? '(existing)' : '(NEW)';
                    mtrace("  Target CM:{$tm->id} {$status} mod={$modname} instance={$tm->instance} section={$tm->section}");
                    if (!$wasbefore) {
                        $newmods[] = $tm;
                    }
                }
                mtrace("  Total new modules created: " . count($newmods));
                mtrace("--- End target modules after restore ---");
            } catch (\Throwable $e) {
                mtrace("import failed: " . $e->getMessage());
                $note .= "import failed: " . $e->getMessage() . '<br>';
                if (trim($e->getMessage()) == 'Table "backup_files_temp" already exists') {
                    $dbman = $DB->get_manager();
                    $dbman->drop_table(new \xmldb_table('backup_ids_temp'));
                    $dbman->drop_table(new \xmldb_table('backup_files_temp'));
                }
            }

            // 2. Proccess Check link to source course
            local_rollover_wizard_update_internal_links($rolloverqueue, $enabled);

            // 3. Proccess import course setting to target course.

            foreach ($cmids as $cmid) {
                if ($cmid === 'coursesettings') {
                    try {
                        $fs = get_file_storage();
                        $oldtargetcourse = $DB->get_record('course', ['id' => $targetcourseid]);
                        $oldhasfile = false;

                        $oldtargetcontext = \context_course::instance($oldtargetcourse->id);

                        $sql = "SELECT itemid, filename
                        FROM {files}
                        WHERE component='course'
                            AND filearea='overviewfiles'
                            AND contextid=:contextid LIMIT 1";
                        $filerecord = $DB->get_record_sql($sql, ['contextid' => $oldtargetcontext->id]);
                        $file = null;
                        if (!empty($filerecord)) {
                            $file = $fs->get_file($oldtargetcontext->id, 'course', 'overviewfiles', 0, '/', $filerecord->filename);
                            $oldhasfile = true;
                        }

                        $backuptempdir = make_backup_temp_directory('');
                        $packer = get_file_packer('application/vnd.moodle.backup');
                        $admin = get_admin();
                        if (!$admin) {
                            mtrace("Error: No admin account was found");
                            $a = new stdclass();
                            $a->userid = $rolloverqueue->userid;
                            $a->courseid = $courseid;
                            $a->capability = 'none';
                            throw new backup_controller_exception('admin_user_missing', $a);
                        }
                        $bc = new \backup_controller(
                            \backup::TYPE_1COURSE,
                            $sourcecourseid,
                            \backup::FORMAT_MOODLE,
                            \backup::INTERACTIVE_NO,
                            \backup::MODE_GENERAL,
                            $admin->id
                        );
                        foreach ($bc->get_plan()->get_settings() as $setting) {
                            if ($setting->get_status() != \base_setting::NOT_LOCKED) {
                                continue;
                            }
                            $name = $setting->get_name();
                            if ($name == 'filename') {
                                continue;
                            }
                            $value = false;
                            $bc->get_plan()->get_setting($name)->set_value($value);
                        }
                        $bc->execute_plan();

                        $results = $bc->get_results();
                        $results['backup_destination']->extract_to_pathname($packer, "$backuptempdir/test_content_rollover");

                        $bc->destroy();
                        unset($bc);

                        $rc = new \restore_controller(
                            'test_content_rollover',
                            $targetcourseid,
                            \backup::INTERACTIVE_NO,
                            \backup::MODE_GENERAL,
                            $admin->id,
                            \backup::TARGET_CURRENT_ADDING
                        );
                        foreach ($rc->get_plan()->get_settings() as $setting) {
                            if ($setting->get_status() != \base_setting::NOT_LOCKED) {
                                continue;
                            }
                            $name = $setting->get_name();
                            $value = false;
                            if ($name == 'overwrite_conf') {
                                $value = true;
                            }
                            $rc->get_plan()->get_setting($name)->set_value($value);
                        }
                        if (!$rc->execute_precheck()) {
                            $a = new stdclass();
                            $a->userid = $rolloverqueue->userid;
                            $a->courseid = $courseid;
                            $a->capability = 'none';
                            throw new backup_controller_exception('course_settings_precheck_failed', $a);
                        }
                        $rc->execute_plan();
                        $rc->destroy();

                        // Course setting update.
                        mtrace("--- Course settings update ---");
                        mtrace("  Target course ID: {$targetcourseid}");
                        mtrace("  Summary before: " . substr($oldtargetcourse->summary ?? '', 0, 100));
                        mtrace("  Visible before: {$oldtargetcourse->visible}");
                        mtrace("  Startdate before: {$oldtargetcourse->startdate}");
                        mtrace("  Enddate before: {$oldtargetcourse->enddate}");
                        mtrace("  Idnumber before: {$oldtargetcourse->idnumber}");

                        $targetcourse = $DB->get_record('course', ['id' => $targetcourseid]);
                        $targetcourse->summary = $oldtargetcourse->summary;
                        $targetcourse->summaryformat = $oldtargetcourse->summaryformat;
                        $targetcourse->visible = $oldtargetcourse->visible;
                        $targetcourse->visibleold = $oldtargetcourse->visibleold;
                        $targetcourse->startdate = $oldtargetcourse->startdate;
                        $targetcourse->enddate = $oldtargetcourse->enddate;
                        $targetcourse->idnumber = $oldtargetcourse->idnumber;
                        $DB->update_record('course', $targetcourse);

                        mtrace("  Summary after: " . substr($targetcourse->summary ?? '', 0, 100));
                        mtrace("  Visible after: {$targetcourse->visible}");
                        mtrace("  Startdate after: {$targetcourse->startdate}");
                        mtrace("  Enddate after: {$targetcourse->enddate}");
                        mtrace("  Idnumber after: {$targetcourse->idnumber}");
                        mtrace("--- End course settings update ---");
                        $targetcontext = \context_course::instance($targetcourse->id);
                        $sql = "SELECT itemid, filename
                        FROM {files}
                        WHERE component='course'
                            AND filearea='overviewfiles'
                            AND contextid=:contextid LIMIT 1";
                        $filerecord = $DB->get_record_sql($sql, ['contextid' => $targetcontext->id]);
                        $file = null;
                        if (!$oldhasfile) {
                            if (!empty($filerecord)) {
                                $file = $fs->get_file($targetcontext->id, 'course', 'overviewfiles', 0, '/', $filerecord->filename);
                            }
                            if ($file) {
                                $file->delete();
                            }
                        }
                    } catch (\Throwable $e) {
                        mtrace("Course Settings failed: " . $e->getMessage());
                        $note .= "Course Settings failed: " . $e->getMessage() . '<br>';
                    }
                }
            }

                // $coursetarget = $DB->get_record("course", ["id" => $targetcourseid], "*", MUST_EXIST);
                // $coursecontext = context_course::instance($coursetarget->id);
                // local_rollover_wizard_check_question_bank($coursetarget,$coursecontext);

            rebuild_course_cache($rolloverqueue->targetcourseid, true);
            if (empty($note)) {
                $rolloverqueue->status = ROLLOVER_WIZARD_SUCCESS;
            } else {
                $rolloverqueue->status = ROLLOVER_WIZARD_PARTLYSUCCESS;
                $rolloverqueue->note = $note;
            }

            $rolloverqueue->rolledovercmids = $rolledovercmids;

            $DB->update_record('local_rollover_wizard_log', $rolloverqueue);
        }

        // End of Rollover Blocks.
        // Purge Caches.
        rebuild_course_cache($rolloverqueue->targetcourseid, true);
        mtrace('TaskID ' . $rolloverqueue->taskid . ' finished.');
        $setting = get_config('local_rollover_wizard');
        if (!empty($setting->enable_email_notification) && $setting->enable_email_notification == 1) {
            if ($rolloverqueue->status === ROLLOVER_WIZARD_SUCCESS) {
                try {
                    mtrace('Rollover process - Start sending email out.');
                    local_rollover_wizard_send_email($rolloverqueue);
                    mtrace('Rollover process - Sending email finished.');
                } catch (\Exception $e) {
                    mtrace("Error at sending email out: " . $e->getMessage());
                }
            }
        }
        mtrace('Rollover process finished.');
    }

}


/**
 * Check question bank existence or validity for the given course context.
 *
 * This function performs internal checks related to the question bank
 * for the target course during the rollover wizard process.
 *
 * @param stdClass $coursetarget The target course object.
 * @param context  $coursecontext The course context object.
 *
 * @return void
 */
function local_rollover_wizard_check_question_bank($coursetarget, $coursecontext) {
        global $DB;
        // Get mod quiz from target course
        $quizzes = $DB->get_records('quiz', ['course' => $coursetarget->id]);
    foreach ($quizzes as $q) {
        $cm = get_coursemodule_from_instance('quiz', $q->id, $q->course, false, MUST_EXIST);
        $quizobjs = new quiz($q, $cm, $coursetarget);
        $slots[] = $quizobjs->get_structure()->get_slots();
        foreach ($quizobjs->get_structure()->get_slots() as $key => $value) {
            $categoryquiz[] = $value->category;
        }
    }

    if ($categoryquiz) {
        $newcategory = array_unique($categoryquiz);
    }
        $fields = 'id, parent, name, contextid';
    if ($categories = $DB->get_records('question_categories', ['contextid' => $coursecontext->id], 'parent', $fields)) {
        $categories = sort_categories_by_tree($categories);
        $categoryids = array_column($categories, "id");
        $contextidcategory = array_column($categories, "contextid");
        $contextidcategory = array_column($categories, "contextid");
        $contextidcategory = array_unique($contextidcategory);
        if (!empty($contextidcategory)) {
            $sql = "
            SELECT qbe.id AS question_id,
            qbe.questioncategoryid,
            COALESCE(COUNT(qr.questionbankentryid), 0) AS usage_count
            FROM {question_bank_entries} qbe
            LEFT JOIN {question_references} qr ON qr.questionbankentryid = qbe.id
            WHERE qbe.questioncategoryid IN (
                SELECT qc.id FROM mdl_question_categories qc
                WHERE qc.contextid =:contextid
            )
            GROUP BY qbe.id, qbe.questioncategoryid
            ORDER BY qbe.id DESC";
            $result = $DB->get_records_sql($sql, ["contextid" => $contextidcategory[0]]);
            $allzerousage = true;
            $categoryidremove = [];

            foreach ($result as $entry) {
                if ($entry->usage_count > 0) {
                    $allzerousage = false;
                    break;
                }
                $categoryidremove[] = $entry->questioncategoryid;
            }
            mtrace(json_encode($quizzes));
            mtrace(json_encode($newcategory));
            mtrace(json_encode($categoryidremove));

            if ($allzerousage) {
                if (!empty($categoryidremove)) {
                    foreach ($categoryidremove as $categoryid) {
                        if (empty($quizzes)) {
                            $DB->delete_records("question_bank_entries", ["questioncategoryid" => $categoryid]);
                            $DB->delete_records("question_categories", ["id" => $categoryid]);
                        }
                        if (!empty($newcategory)) {
                            if (!in_array($categoryid, $newcategory)) {
                                $DB->delete_records("question_bank_entries", ["questioncategoryid" => $categoryid]);
                                $DB->delete_records("question_categories", ["id" => $categoryid]);
                            }
                        }
                    }
                }
            }

        }
    }
}

/**
 * Creates missing course section(s) and rebuilds course cache
 *
 * @param int|stdClass $courseorid course id or course object
 * @param int|array $sections list of relative section numbers to create
 * @return bool if there were any sections created
 */
function local_rollover_wizard_course_create_sections_if_missing(
    $targetcourseid,
    $sourcecourseid,
    $checksections = false,
    $included = []
) {

    $sections = array_keys(get_fast_modinfo($sourcecourseid)->get_section_info_all());
    if (!is_array($sections)) {
        $sections = [$sections];
    }
    $originalsections = get_fast_modinfo($sourcecourseid)->get_section_info_all();
    $existing = array_keys(get_fast_modinfo($targetcourseid)->get_section_info_all());
    if ($newsections = array_diff($sections, $existing)) {
        foreach ($newsections as $sectionnum) {
            $originalsection = $originalsections[$sectionnum];
            local_rollover_wizard_course_create_section($targetcourseid, $sectionnum, true, $originalsection->visible);
        }
        return true;
    }
    return false;
}

/**
 * Rewrites the summary for a course during the rollover wizard.
 *
 * This function modifies the summary based on the provided source and target sections.
 *
 * @param stdClass $sourcesection The source section object.
 * @param stdClass $targetsection The target section object.
 * @return string The rewritten summary string.
 */
function local_rollover_wizard_rewrite_summary($sourcesection, $targetsection) {
    global $DB;
    $summary = $sourcesection->summary;
    $sourcecontext = \context_course::instance($sourcesection->course);
    $targetcontext = \context_course::instance($targetsection->course);

    $doc = new DOMDocument;
    $doc->preserveWhiteSpace = false;
    @$doc->loadHTML('<?xml encoding="utf-8" ?><div>' . $summary . '</div>');
    $xpath = new DOMXpath($doc);
    $rawsrcs = ['//img/@src', '//a/@href'];

    foreach ($rawsrcs as $rawsrc) {
        $srcs = $xpath->query($rawsrc);
        foreach ($srcs as $src) {
            $originalurl = $src->nodeValue;

            // Parse the URL to handle both @@PLUGINFILE@@ and full pluginfile.php URLs
            $urlinfo = local_rollover_wizard_parse_file_url($originalurl);

            if (!$urlinfo || empty($urlinfo['filename'])) {
                continue;
            }

            // Extract just the filename for file operations
            $filename = $urlinfo['filename'];

            // Check if file already exists in target context with correct itemid
            $sql = "SELECT itemid
                    FROM {files}
                    WHERE component='course'
                        AND filearea='section'
                        AND " . $DB->sql_compare_text('filename') . "=" . $DB->sql_compare_text(':filename') . "
                        AND contextid=:contextid
                        AND itemid=:itemid
                        LIMIT 1";
            $fileitemid = $DB->get_field_sql($sql, [
                'contextid' => $targetcontext->id,
                'filename' => $filename,
                'itemid' => $targetsection->id,
            ]);

            if (empty($fileitemid)) {
                // File doesn't exist in target, need to copy it
                $fs = get_file_storage();

                // Try to find source file in various locations
                $sourcefile = local_rollover_wizard_find_source_file($fs, $urlinfo, $sourcecontext, $sourcesection);

                if (!$sourcefile) {
                    // Log the missing file for debugging
                    debugging("Could not find source file: {$filename} in source course {$sourcesection->course}", DEBUG_DEVELOPER);
                    continue;
                }

                // Copy file to target context with correct itemid
                $newfilerecord = [
                    'contextid' => $targetcontext->id,
                    'component' => 'course',
                    'filearea' => 'section',
                    'itemid' => $targetsection->id,
                    'filepath' => '/',
                    'filename' => $filename,
                    'timecreated' => time(),
                    'timemodified' => time(),
                ];

                $newfile = $fs->create_file_from_storedfile($newfilerecord, $sourcefile);

                if ($newfile) {
                    $fileitemid = $targetsection->id;
                }
            } else {
                $fileitemid = $targetsection->id; // Ensure we use the correct target section ID
            }

            // Replace URL with proper @@PLUGINFILE@@ format
            if (!empty($fileitemid)) {
                $newurl = '@@PLUGINFILE@@/' . $filename;
                $summary = str_replace($originalurl, $newurl, $summary);
            }
        }
    }

    $summary = local_rollover_wizard_rewrite_summary_hyperlink_section($sourcesection, $targetsection);
    return $summary;
}
/**
 * Rewrite file URLs in the intro/summary field from source module to target module
 * using the @@PLUGINFILE@@ format.
 *
 * This is typically used during course copy/rollover to ensure that
 * file references are correctly adjusted in the new context.
 *
 * @param stdClass $sourcemodule The source module object (original course).
 * @param stdClass $targetmodule The target module object (copied course).
 * @return void
 */
function local_rollover_wizard_rewrite_format_intro($sourcemodule, $targetmodule) {
    global $DB;

    $summary = $sourcemodule->intro;
    $sourcecontext = context_module::instance($sourcemodule->coursemodule);
    $targetcontext = context_module::instance($targetmodule->coursemodule);

    $doc = new DOMDocument;
    $doc->preserveWhiteSpace = false;
    @$doc->loadHTML('<?xml encoding="utf-8" ?><div>' . $summary . '</div>');
    $xpath = new DOMXpath($doc);
    $rawsrcs = ['//img/@src', '//a/@href'];

    foreach ($rawsrcs as $rawsrc) {
        $srcs = $xpath->query($rawsrc);
        foreach ($srcs as $src) {
            $nameonly = str_replace('@@PLUGINFILE@@/', '', $src->nodeValue);
            $nameonly = explode('?', $nameonly)[0];
            $nameonly = urldecode($nameonly);
            $sql = "SELECT itemid
                    FROM {files}
                    WHERE component='mod{$targetmodule->modname}'
                        AND filearea='intro'
                        AND " . $DB->sql_compare_text('filename') . "=" . $DB->sql_compare_text(':filename') . "
                        AND contextid=:contextid LIMIT 1";
            $fileitemid = $DB->get_field_sql($sql, ['contextid' => $targetcontext->id, 'filename' => $nameonly]);
            if (empty($fileitemid)) {
                $fs = get_file_storage();
                $file = $fs->get_file(
                    $sourcecontext->id,
                    'mod_' . $sourcemodule->modname,
                    'intro',
                    $sourcemodule->id,
                    '/',
                    $nameonly);
                if (!$file) {
                    continue;
                }
                $newfilerecord = [
                    'contextid' => $targetcontext->id,
                    'component' => $file->get_component(),
                    'filearea' => $file->get_filearea(),
                    'itemid' => $targetmodule->id,
                    'filepath' => $file->get_filepath(),
                    'filename' => $file->get_filename(),
                    'timecreated' => time(),
                    'timemodified' => time(),
                ];
                $fs->create_file_from_storedfile($newfilerecord, $file);
                $fileitemid = $DB->get_field_sql($sql, ['contextid' => $targetcontext->id, 'filename' => $nameonly]);
            }
            if (!empty($fileitemid)) {
                $summary = str_replace($src->nodeValue, '@@PLUGINFILE@@/' . $nameonly, $summary);
            }
        }
    }
    return $summary;
}
/**
 * Fixes image references within HTML blocks during a rollover wizard.
 *
 * This function adjusts image paths or URLs within the HTML content.
 *
 * @param int $sourceblockid The ID of the source HTML block.
 * @param int $targetblockid The ID of the target HTML block.
 * @param string $content The HTML content to be processed.
 * @return void The modified HTML content with fixed image references.
 */
function local_rollover_wizard_htmlblokcs_imagefix($sourceblockid, $targetblockid, $content) {
    global $DB;
    $sourcecontext = \context_block::instance($sourceblockid);
    $targetcontext = \context_block::instance($targetblockid);
    $doc = new DOMDocument;
    $doc->preserveWhiteSpace = false;
    @$doc->loadHTML('<?xml encoding="utf-8" ?><div>' . $content . '</div>');
    $xpath = new DOMXpath($doc);
    $rawsrcs = ['//img/@src', '//a/@href'];
    foreach ($rawsrcs as $rawsrc) {
        $srcs = $xpath->query($rawsrc);
        foreach ($srcs as $src) {
            $nameonly = str_replace('@@PLUGINFILE@@/', '', $src->nodeValue);
            $nameonly = explode('?', $nameonly)[0];
            $nameonly = urldecode($nameonly);

            $sql = "SELECT itemid
                    FROM {files}
                    WHERE component='course'
                        AND filearea='section'
                        AND " . $DB->sql_compare_text('filename') . "=" . $DB->sql_compare_text(':filename') . "
                        AND contextid=:contextid LIMIT 1";
            $fileitemid = $DB->get_field_sql($sql, ['contextid' => $targetcontext->id, 'filename' => $nameonly]);
            if (empty($fileitemid)) {

                $fs = get_file_storage();

                // Get Source file.
                $file = $fs->get_file($sourcecontext->id, 'block_html', 'content', 0, '/', $nameonly);
                if (!$file) {
                    continue;
                }
                $newfilerecord = [
                    'contextid' => $targetcontext->id,
                    'component' => $file->get_component(),
                    'filearea' => $file->get_filearea(),
                    'itemid' => 0,
                    'filepath' => $file->get_filepath(),
                    'filename' => $file->get_filename(),
                    'timecreated' => time(),
                    'timemodified' => time(),
                ];
                $fs->create_file_from_storedfile($newfilerecord, $file);

                $fileitemid = $DB->get_field_sql($sql, ['contextid' => $targetcontext->id, 'filename' => $nameonly]);
            }
        }
    }
}
/**
 * Sends an email related to the rollover wizard process.
 *
 * This function dispatches an email based on the provided rollover queue data.
 *
 * @param stdClass $rolloverqueue The rollover queue data.
 * @return void
 */
function local_rollover_wizard_send_email($rolloverqueue) {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/course/lib.php');
    $subject = 'Course content rollover has completed.';

    $htmlemmailtemplate = get_string('emailtemplate', 'local_rollover_wizard');

    $reportlink = $CFG->wwwroot . '/course/view.php?id=' . $rolloverqueue->targetcourseid;
    $reportlink = "<a href='$reportlink'>$reportlink</a>";

    $emailuser = $DB->get_record('user', ['id' => $rolloverqueue->userid]);

    $htmlemmailtemplate = str_replace('{FULLNAME}', "$emailuser->firstname $emailuser->lastname", $htmlemmailtemplate);
    $htmlemmailtemplate = str_replace('{REPORT-LINK}', $reportlink, $htmlemmailtemplate);

    $fromuser = core_user::get_noreply_user();
    // New approach.
    $eventdata = new \core\message\message();
    $eventdata->component = 'local_rollover_wizard';
    $eventdata->name = 'content_rolledover_wizard';
    $eventdata->userfrom = \core_user::get_noreply_user();
    $eventdata->userto = $emailuser;
    $eventdata->subject = $subject;
    $eventdata->fullmessage = $htmlemmailtemplate;
    $eventdata->fullmessageformat = FORMAT_PLAIN;
    $eventdata->fullmessagehtml = $htmlemmailtemplate;
    $eventdata->smallmessage = $htmlemmailtemplate;
    $eventdata->notification = 1;
    $eventdata->contexturl = (new moodle_url('/course/view.php', ['id' => $rolloverqueue->targetcourseid]))->out();
    $eventdata->contexturlname = 'Rollover Wizard';
    $eventdata->courseid = 0;
    message_send($eventdata);
}


/**
 * Creates a course section and adds it to the specified position
 *
 * @param int|stdClass $courseorid course id or course object
 * @param int $position position to add to, 0 means to the end. If position is greater than
 *        number of existing secitons, the section is added to the end. This will become sectionnum of the
 *        new section. All existing sections at this or bigger position will be shifted down.
 * @param bool $skipcheck the check has already been made and we know that the section with this position does not exist
 * @return stdClass created section object
 */
function local_rollover_wizard_course_create_section($courseorid, $position = 0, $skipcheck = false, $visible = 1) {
    global $DB;
    $courseid = is_object($courseorid) ? $courseorid->id : $courseorid;

    // Find the last sectionnum among existing sections.
    if ($skipcheck) {
        $lastsection = $position - 1;
    } else {
        $lastsection = (int) $DB->get_field_sql('SELECT max(section) from {course_sections} WHERE course = ?', [$courseid]);
    }

    // First add section to the end.
    $cw = new stdClass();
    $cw->course = $courseid;
    $cw->section = $lastsection + 1;
    $cw->summary = '';
    $cw->summaryformat = FORMAT_HTML;
    $cw->sequence = '';
    $cw->name = null;
    $cw->visible = $visible;
    $cw->availability = null;
    $cw->timemodified = time();
    $cw->id = $DB->insert_record("course_sections", $cw);

    // Now move it to the specified position.
    if ($position > 0 && $position <= $lastsection) {
        $course = is_object($courseorid) ? $courseorid : get_course($courseorid);
        move_section_to($course, $cw->section, $position, true);
        $cw->section = $position;
    }

    core\event\course_section_created::create_from_section($cw)->trigger();

    rebuild_course_cache($courseid, true);
    return $cw;
}

/**
 * Checks if a course should be processed by a cron task during the rollover wizard.
 *
 * Determines if the course size exceeds the configured threshold for cron processing.
 *
 * @param int $courseid The ID of the course to check.
 * @return bool True if the course should be processed by cron, false otherwise.
 */
function local_rollover_wizard_is_crontask($courseid) {
    global $DB;
    $setting = get_config('local_rollover_wizard');
    $iscron = false;
    if (!empty($setting->enable_cron_schedulling) && $setting->enable_cron_schedulling == 1) {
        $iscron = false;
        $coursesize = $DB->get_record('rollover_wizard_coursesize', ['courseid' => $courseid]);
        if ($coursesize) {
            $maxfilesize = $setting->cron_size_threshold * 1024 ** 3;
            $iscron = ((int) $coursesize->size) >= $maxfilesize;
        }
    }

    return $iscron;
}


/**
 * Checks if a course should be processed by a cron task during the rollover wizard.
 *
 * Determines if the course size exceeds the configured threshold for cron processing.
 *
 * @param int $courseid The ID of the course to check.
 * @return bool True if the course should be processed by cron, false otherwise.
 */
function local_rollover_wizard_is_limit_question($courseid) {
    global $DB;
    $setting = get_config('local_rollover_wizard');
    $course = $DB->get_record("course", ["id" => $courseid]);
    $limitquestionbank = (int)($setting->cron_limit_question);
    list($totalquestionbank, $questionbank) = local_rollover_wizard_check_total_question_bank_course($course);
    $iscron = false;
    if ($totalquestionbank >= $limitquestionbank) {
        $iscron = true;
    }

    return $iscron;
}

/**
 * Calculates the total file size for a course.
 *
 * This function retrieves the size of files associated with blocks, course modules,
 * and the course itself, returning the total size.
 *
 * @param int $courseid The ID of the course to calculate file size for.
 * @return stdClass An object containing the course ID (`id`) and total file size (`filesize`).
 */
function local_rollover_wizard_course_filesize($courseid) {
    global $DB;
    // New Code.
    $filesize = 0;
    $blockquery = "SELECT c.id, SUM(f.filesize) AS filesize
    FROM {block_instances} bi
    JOIN {context} cx1 ON cx1.contextlevel = " . CONTEXT_BLOCK . " AND cx1.instanceid = bi.id
    JOIN {context} cx2 ON cx2.contextlevel = " . CONTEXT_COURSE . " AND cx2.id = bi.parentcontextid
    JOIN {course} c ON c.id = cx2.instanceid
    JOIN {files} f ON f.contextid = cx1.id
    WHERE c.id = $courseid
    GROUP BY c.id";
    if ($record = $DB->get_record_sql($blockquery)) {
        $filesize += $record->filesize;
    }

    $cmquery = "SELECT c.id, SUM(f.filesize) AS filesize
    FROM {course_modules} cm
    JOIN {context} cx ON cx.contextlevel = " . CONTEXT_MODULE . " AND cx.instanceid = cm.id
    JOIN {course} c ON c.id = cm.course
    JOIN {files} f ON f.contextid = cx.id
    WHERE c.id = $courseid
    GROUP BY c.id";
    if ($record = $DB->get_record_sql($cmquery)) {
        $filesize += $record->filesize;
    }
    $coursequery = "SELECT c.id, SUM(f.filesize) AS filesize
    FROM {course} c
    JOIN {context} cx ON cx.contextlevel = " . CONTEXT_COURSE . " AND cx.instanceid = c.id
    JOIN {files} f ON f.contextid = cx.id
    WHERE c.id = $courseid
    GROUP BY c.id";
    if ($record = $DB->get_record_sql($coursequery)) {
        $filesize += $record->filesize;
    }

    $course = new \stdClass();
    $course->filesize = $filesize;
    $course->id = $courseid;
    return $course;
}

/**
 * Retrieves HTML block instances for a specific course.
 *
 * This function retrieves all block instances with the block name "html" associated
 * with the provided course ID.
 *
 * @param int $courseid The ID of the course to retrieve HTML blocks for.
 * @return array An array of objects representing the retrieved HTML block instances.
 */
function local_rollover_wizard_get_htmlblocks_by_course($courseid) {
    global $DB;

    $sql = "SELECT blocks.*
            FROM {course} course
            JOIN {context} context ON context.instanceid = course.id
            JOIN {block_instances} blocks ON context.id = blocks.parentcontextid
            WHERE blocks.blockname IS NOT NULL AND blocks.blockname = 'html' AND course.id = :courseid";

    $coursehtmlblocks = $DB->get_records_sql($sql, ['courseid' => $courseid]);

    return $coursehtmlblocks;
}

/**
 * Rewrite internal hyperlinks in a section summary during course rollover.
 *
 * This function updates internal links in a section summary when duplicating or rolling over
 * a course. It rewrites:
 *  - Course links (course/view.php?id={sourceid}) to point to the new course ID.
 *  - Section links (course/section.php?id={sectionid}) to match section IDs in the target course
 *    based on section number (position).
 *
 * @param stdClass $sourcesection The section object from the source course.
 * @param stdClass $targetsection The corresponding section object in the target course.
 * @return string The updated summary content with rewritten links.
 */
function local_rollover_wizard_rewrite_summary_hyperlink_section($sourcesection, $targetsection) {
    global $DB;
    $summary = $targetsection->summary;
    
    // Get the source and target course IDs
    $sourceid = (int)$sourcesection->course;
    $targetid = (int)$targetsection->course;
    $idtargetsection = (int)$targetsection->id;
    

    // "course/view.php?id={sourceid}" and replace them with the new target course ID.
    $pattern = '/(course\/view\.php\?id=)' . $sourceid . '\b/';
    $replacement = '${1}' . $targetid;
    $summary = preg_replace($pattern, $replacement, $summary);

    // "course/section.php?id={sourceid}" and replace them with the new target course ID.
    $summary = preg_replace_callback(
    '#(?:https?:\/\/[^\s"\'<>]+)?\/mod\/([a-zA-Z0-9_]+)\/view\.php\?id=(\d+)(?:&[a-zA-Z0-9_=&]+)?#',
    function ($matches) use ($DB, $sourceid, $targetid,$idtargetsection) {

        $modname = $matches[1];
        $oldcmid = (int)$matches[2];

        mtrace("Processing link: {$matches[0]}");
        mtrace("Module: {$modname}, oldcmid: {$oldcmid}");
        $oldcm = $DB->get_record('course_modules',
        ['id' => $oldcmid]);

        if (!$oldcm) {
            return $matches[0] . '__NOT_IMPORTED__';
        }

        if ((int)$oldcm->course !== (int)$sourceid) {
            return $matches[0];

        }

        $module = $DB->get_record('modules', ['name' => $modname]);
        if (!$module) {
            mtrace("Module not found");
            return $matches[0] . '__NOT_IMPORTED__';

        }
        $instancetable = $modname;
        if (!$DB->get_manager()->table_exists($instancetable)) {
            mtrace("instancetable not found");
            return $matches[0] . '__NOT_IMPORTED__';

        }

        $oldinstance = $DB->get_record($instancetable, ['id' => $oldcm->instance]);
        if (!$oldinstance) {
            mtrace("oldinstance not found");
            return $matches[0] . '__NOT_IMPORTED__';

        }

        $newinstance = $DB->get_record($instancetable, [
            'course' => $targetid,
            'name'   => $oldinstance->name
        ]);

        if (!$newinstance) {
            return $matches[0] . '__NOT_IMPORTED__';

        }
        
        $newcm = $DB->get_record('course_modules', [
            'course'   => $targetid,
            'module'   => $module->id,
            'instance' => $newinstance->id,
            'section'  => $idtargetsection
        ]);

        if (!$newcm) {
            return $matches[0] . '__NOT_IMPORTED__';
        }

        $newurl = str_replace("id={$oldcmid}", "id={$newcm->id}", $matches[0]);
        mtrace("  Link rewritten: oldcmid={$oldcmid} -> newcmid={$newcm->id} (mod={$modname}, instance={$newinstance->id})");
        mtrace("  Before: {$matches[0]}");
        mtrace("  After:  {$newurl}");

        return $newurl;
    },
    $summary
    );

    $summary = preg_replace(
    '#(<a[^>]+__NOT_IMPORTED__[^"]*"[^>]*>.*?</a>)#',
    '$1 <span class="activity-not-imported">(link to source course – activity not imported)</span>',
    $summary
    );
    $summary = str_replace('__NOT_IMPORTED__', '', $summary);
    
    mtrace("Updated summary for section {$targetsection->id}: $summary");
    return $summary;
}


/**
 * Updates internal course section links during the rollover wizard process.
 *
 * This function updates target course section names, summaries, and visibility
 * based on the source course sections and rollover mode.
 *
 * @param stdClass $rolloverqueue The rollover queue data object.
 * @return void
 */
function local_rollover_wizard_update_internal_links($rolloverqueue, $enabled) {
    global $DB;
    $includedsections = [];
    if ($rolloverqueue->rollovermode == 'previouscourse' && !empty($rolloverqueue->selectedsections)) {
        $includedsections = json_decode($rolloverqueue->selectedsections);
    }
    if ($rolloverqueue->rollovermode == 'blanktemplate' && !empty($rolloverqueue->selectedsections)) {
        $includedsections = json_decode($rolloverqueue->selectedsections);
    }

    $sql = "SELECT id, section, course, name, summary, summaryformat, visible FROM {course_sections} ";
    $sql .= "WHERE course = :courseid AND component IS NULL ORDER BY section ASC";
    $params = [
        'courseid' => $rolloverqueue->sourcecourseid,
    ];

    $sourcecourseid = $rolloverqueue->sourcecourseid;
    $targetcourseid = $rolloverqueue->targetcourseid;
    $sourcesections = $DB->get_records_sql($sql, $params);

    // Update the name and summary of target sections.
    foreach ($sourcesections as $sourcesection) {
        $targetsection = $DB->get_record(
            'course_sections',
            [
                'course' => $rolloverqueue->targetcourseid,
                'section' => $sourcesection->section,
                'component' => null,
            ]
        );

        if (!$targetsection) {
            continue;
        }
        if (!in_array($sourcesection->section, $includedsections) && $rolloverqueue->rollovermode == 'previouscourse') {
            continue;
        }

        // Log section details before update.
        mtrace("--- Section #{$sourcesection->section} update ---");
        mtrace("  Source section ID: {$sourcesection->id} | Target section ID: {$targetsection->id}");
        mtrace("  Source name: " . (empty($sourcesection->name) ? '(empty)' : $sourcesection->name));
        mtrace("  Target name before: " . (empty($targetsection->name) ? '(empty)' : $targetsection->name));
        mtrace("  Source visible: {$sourcesection->visible} | Target visible before: {$targetsection->visible}");

        if ($enabled) {

            if (trim($targetsection->summary) === '') {
                $targetsection->summary = $sourcesection->summary;
                $targetsection->summaryformat = $sourcesection->summaryformat;
            }
            $targetsection->summary = local_rollover_wizard_rewrite_summary(
                $sourcesection,
                $targetsection
            );

        } else {
            mtrace("Skipping URL rewriting for section {$sourcesection->id} as the feature is disabled.");
            $targetsection->summary = $sourcesection->summary;
            $targetsection->summaryformat = $sourcesection->summaryformat;
        }
        
        $targetsection->name = $sourcesection->name;
        $targetsection->visible = $sourcesection->visible;
        $targetsection->timemodified = time();
        $DB->update_record('course_sections', $targetsection);

        // Log section details after update.
        mtrace("  Target name after: " . (empty($targetsection->name) ? '(empty)' : $targetsection->name));
        mtrace("  Target visible after: {$targetsection->visible}");
        mtrace("--- End section #{$sourcesection->section} ---");

        // Copy section images if course format is grid
        $sourcecourse = $DB->get_record('course', ['id' => $sourcecourseid]);
        $courseformat = course_get_format($sourcecourse);
        if ($courseformat->get_format() == 'grid') {
            $sourcesectionid = $sourcesection->id;
            $targetsectionid = $targetsection->id;
            $sourcecoursecontext = context_course::instance($sourcecourseid);
            $targetcoursecontext = context_course::instance($targetcourseid);

            $formatgridimage = $DB->get_record('format_grid_image', ['sectionid' => $sourcesectionid]);
            if (!empty($formatgridimage)) {
                                $fs = get_file_storage();
                $files = $fs->get_area_files($sourcecoursecontext->id, 'format_grid', 'sectionimage', $sourcesectionid);
                foreach ($files as $file) {
                    if (!$file->is_directory()) {
                        $filerecord = new stdClass();
                        $filerecord->contextid = $targetcoursecontext->id;
                        $filerecord->component = 'format_grid';
                        $filerecord->filearea = 'sectionimage';
                        $filerecord->itemid = $targetsectionid;
                        $filerecord->filename = $formatgridimage->image;
                        $existingfile = $fs->get_file($targetcoursecontext->id, 'format_grid', 'sectionimage', $targetsectionid, $file->get_filepath(), $formatgridimage->image);
                        $newfile = $existingfile ?: $fs->create_file_from_storedfile($filerecord, $file);
                        if ($newfile) {
                            // $DB->set_field('format_grid_image', 'contenthash', $newfile->get_contenthash(), array('sectionid' => $filesectionid));
                            $gridimage = $DB->get_record('format_grid_image', ['sectionid' => $targetsectionid]);
                            if (empty($gridimage)) {
                                $gridimage = new \stdClass();
                                $gridimage->sectionid = $targetsectionid;
                                $gridimage->courseid = $targetcourseid;
                                $gridimage->image = $formatgridimage->image;
                                $gridimage->displayedimagestate = 0;
                                $gridimage->contenthash = $newfile->get_contenthash();
                                $DB->insert_record('format_grid_image', $gridimage);
                            } else {
                                $gridimage->sectionid = $targetsectionid;
                                $gridimage->courseid = $targetcourseid;
                                $gridimage->image = $formatgridimage->image;
                                $gridimage->displayedimagestate = 0;
                                $gridimage->contenthash = $newfile->get_contenthash();
                                $DB->update_record('format_grid_image', $gridimage);
                            }
                        }
                        break;
                    }
                }
            }
        }
    }
}

/**
 * Retrieves all activities associated with a specific course section.
 *
 * This function retrieves all course module records for the provided section ID.
 *
 * @param int $sectionid The ID of the course section to retrieve activities for.
 * @return array An array of objects representing the retrieved course module records.
 */
function get_activities_by_section($sectionid) {
    global $DB;
    $contents = $DB->get_records_sql("SELECT * FROM {course_modules} WHERE section = :sectionid", ['sectionid' => $sectionid]);
    return $contents;
}

/**
 * Logs mtrace output to the process log table, appending to a single row per task.
 *
 * Stores each line of mtrace output generated during a rollover process into a
 * single row in local_rollover_wizard_processlog, appending to the logline field.
 * This gives one row per task with the complete log in one column.
 *
 * @param int $taskid The rollover task ID.
 * @param string $logline The mtrace output line to log.
 * @param string $source The file or entry point that triggered this process (e.g. 'rollover_wizard_background.php').
 * @return void
 */
function local_rollover_wizard_log_process($taskid, $logline, $source = '') {
    global $DB;

    // Check if process logging is enabled.
    // get_config() returns false if the setting has never been saved.
    // Default to enabled in that case.
    $enabled = get_config('local_rollover_wizard', 'enable_process_log');
    if ($enabled !== false && empty($enabled)) {
        return;
    }

    if (empty(trim($logline))) {
        return;
    }

    $existing = $DB->get_record('local_rollover_wizard_processlog', ['taskid' => $taskid]);
    $now = time();

    if ($existing) {
        // Append to existing log.
        $existing->logline .= $logline;
        $existing->timemodified = $now;
        $DB->update_record('local_rollover_wizard_processlog', $existing);
    } else {
        // Create new log row.
        $record = new \stdClass();
        $record->taskid = $taskid;
        $record->source = $source;
        $record->logline = $logline;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $DB->insert_record('local_rollover_wizard_processlog', $record);
    }
}

/**
 * Custom error handler to capture PHP errors/warnings during rollover and log them.
 *
 * @param int $errno The level of the error raised.
 * @param string $errstr The error message.
 * @param string $errfile The filename that the error was raised in.
 * @param int $errline The line number the error was raised in.
 * @return bool False to let the standard error handler continue.
 */
function local_rollover_wizard_error_handler($errno, $errstr, $errfile, $errline) {
    // Determine the error type string.
    $errortypes = [
        E_ERROR => 'Fatal Error',
        E_WARNING => 'Warning',
        E_PARSE => 'Parse Error',
        E_NOTICE => 'Notice',
        E_CORE_ERROR => 'Core Error',
        E_CORE_WARNING => 'Core Warning',
        E_COMPILE_ERROR => 'Compile Error',
        E_COMPILE_WARNING => 'Compile Warning',
        E_USER_ERROR => 'User Error',
        E_USER_WARNING => 'User Warning',
        E_USER_NOTICE => 'User Notice',
        E_STRICT => 'Strict Notice',
        E_RECOVERABLE_ERROR => 'Recoverable Error',
        E_DEPRECATED => 'Deprecated',
        E_USER_DEPRECATED => 'User Deprecated',
    ];

    $errtype = $errortypes[$errno] ?? 'Unknown Error';
    $logline = "[PHP {$errtype}] {$errstr} in {$errfile} on line {$errline}\n";

    // Determine taskid and source from constants.
    $taskid = defined('LOCAL_RW_TASKID') ? LOCAL_RW_TASKID : 0;
    $source = defined('LOCAL_RW_SOURCE') ? LOCAL_RW_SOURCE : '';
    local_rollover_wizard_log_process($taskid, $logline, $source);

    // Let the standard PHP error handler continue (false = use standard handler).
    return false;
}

/**
 * Mtrace wrapper callback for logging rollover process output.
 *
 * Designed to be used as $CFG->mtrace_wrapper. Logs each mtrace line to the
 * process log table AND writes it to STDOUT so the user still sees progress.
 *
 * @param string $string The trace string.
 * @param string $eol The end-of-line character(s).
 * @return void
 */
function local_rollover_wizard_mtrace_wrapper($string, $eol = "\n") {
    global $CFG;
    $line = $string . $eol;

    // Determine taskid and source from constants.
    $taskid = defined('LOCAL_RW_TASKID') ? LOCAL_RW_TASKID : 0;
    $source = defined('LOCAL_RW_SOURCE') ? LOCAL_RW_SOURCE : '';
    local_rollover_wizard_log_process($taskid, $line, $source);

    // Also write to STDOUT so the user sees progress.
    if (defined('STDOUT')) {
        fwrite(STDOUT, $line);
    } else {
        echo $line;
    }
    flush();
}

/**
 * Register the error handler and shutdown function for capturing PHP errors during rollover.
 *
 * Call this at the start of any rollover entry point (background script, cron task, etc.)
 * to ensure PHP errors and warnings are captured in the process log.
 *
 * @return void
 */
function local_rollover_wizard_register_error_handler() {
    // Register error handler for warnings, notices, deprecations, etc.
    set_error_handler('local_rollover_wizard_error_handler', E_ALL & ~E_DEPRECATED);

    // Register shutdown function to catch fatal errors.
    register_shutdown_function(function () {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            $errortypes = [
                E_ERROR => 'Fatal Error',
                E_PARSE => 'Parse Error',
                E_CORE_ERROR => 'Core Error',
                E_COMPILE_ERROR => 'Compile Error',
            ];
            $errtype = $errortypes[$error['type']] ?? 'Fatal Error';
            $logline = "[PHP {$errtype}] {$error['message']} in {$error['file']} on line {$error['line']}\n";

            $taskid = defined('LOCAL_RW_TASKID') ? LOCAL_RW_TASKID : 0;
            $source = defined('LOCAL_RW_SOURCE') ? LOCAL_RW_SOURCE : '';
            local_rollover_wizard_log_process($taskid, $logline, $source);
        }
    });
}

/**
 * Count total number of questions in the question bank for a given course.
 *
 * This function checks the number of questions available in the question bank
 * of the specified course. It is useful for diagnostics or validating course
 * integrity before performing operations like rollover.
 *
 * @param stdClass $course The course object.
 * @return array Array containing total questions count and questions array [$totalquestion, $questions].
 */
function local_rollover_wizard_check_total_question_bank_course($course) {
    global $DB;
    $sql = "
    SELECT c.id AS category_id,
        c.name AS category_name,ctx.instanceid,
        (SELECT COUNT(1)
        FROM {question} q
        JOIN {question_versions} qv ON qv.questionid = q.id
        JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
        WHERE q.parent = 0  -- Hanya pertanyaan top-level
            AND qbe.questioncategoryid = c.id
            AND qv.status = 'ready'
            AND qv.version = (
                SELECT MAX(v.version)
                FROM mdl_question_versions v
                WHERE v.questionid = q.id
            )
            ) AS questioncount
            FROM mdl_question_categories c
            JOIN mdl_context ctx ON ctx.id = c.contextid
            JOIN mdl_course co ON co.id = ctx.instanceid
            WHERE co.id = :id
            ORDER BY c.name;
        ";
    $questions = $DB->get_records_sql($sql, ["id" => $course->id]);
    $totalquestion = 0;
    if ($questions) {
        $totalquestion = array_sum(array_column($questions, 'questioncount'));
    }
    return [$totalquestion, $questions];
}

/**
 * Replaces pluginfile.php URLs with @@PLUGINFILE@@ in course section summaries.
 *
 * This function searches all course_sections with summaries containing
 * 'pluginfile.php' and replaces them with Moodle's @@PLUGINFILE@@ placeholder.
 * It respects a configurable limit set in the plugin settings.
 *
 * @return void
 */
function local_rollover_wizard_replace_urls_section() {
    global $CFG, $DB;
    require_once("{$CFG->dirroot}/local/rollover_wizard/lib.php");

    $limit = (int) get_config('local_rollover_wizard', 'replace_url_limit');
    $sql = "
    SELECT cs.id, cs.summary, cs.course, cs.section, c.fullname
        FROM {course_sections} cs
        JOIN {course} c ON c.id = cs.course
        LEFT JOIN {local_rollover_wizard_sectionlog} rsl ON rsl.sectionid = cs.id
        WHERE rsl.id IS NULL
          AND (cs.summary REGEXP :href_pattern
           OR cs.summary REGEXP :src_pattern)";
    $params = [
        'href_pattern' => 'href=[\"\'][^\"\']*pluginfile\\.php[^\"\']*[\"\']',
        'src_pattern' => 'src=[\"\'][^\"\']*pluginfile\\.php[^\"\']*[\"\']',
    ];
    if ($limit > 0) {
        $sql .= " LIMIT {$limit}";
    }

    $sections = $DB->get_records_sql($sql, $params);
    if (empty($sections)) {
        mtrace("No sections with pluginfile.php URLs found.");
        return;
    }

    $processedcount = 0;
    $successcount = 0;
    $errorcount = 0;
    $filescopied = [];

    mtrace("Processing " . count($sections) . " sections with pluginfile.php URLs");

    foreach ($sections as $section) {
        $processedcount++;
        $summary = $section->summary;
        $original = $summary;
        $coursecontext = context_course::instance($section->course);
        $sectionfilescopied = [];

        // Enhanced pattern to capture full pluginfile.php URLs
        $pattern = '/(\w+)=["\']([^"\']*pluginfile\.php[^"\']*\/([^\/"\']+\.[^\/"\']+))["\']/i';

        $summary = preg_replace_callback($pattern, function ($matches) use ($coursecontext, $section, &$sectionfilescopied) {
            $attribute = $matches[1];
            $fullurl = $matches[2];
            $filename = $matches[3];

            mtrace("  Processing URL: $fullurl");

            // Try to copy file to section filearea
            $result = local_rollover_wizard_copy_file_to_section($fullurl, $coursecontext, $section->id);

            if ($result['success']) {
                mtrace("    ✓ File copied successfully: {$result['fileinfo']['filename']}");
                $sectionfilescopied[] = $result['fileinfo'];
                return $attribute . '="' . $result['newurl'] . '"';
            } else {
                mtrace("    ⚠ File copy failed: {$result['error']}");
                // Still convert URL format even if file copying failed
                $urlinfo = local_rollover_wizard_parse_file_url($fullurl);
                if ($urlinfo && !empty($urlinfo['filename'])) {
                    return $attribute . '="@@PLUGINFILE@@/' . $urlinfo['filename'] . '"';
                }
                // Fallback to original behavior
                $filename = urldecode($filename);
                return $attribute . '="@@PLUGINFILE@@/' . basename($filename) . '"';
            }
        }, $summary);

        // Update section if summary changed
        if ($summary !== $original) {
            $successcount++;

            // Update the section record
            $DB->update_record('course_sections', (object)[
                'id' => $section->id,
                'summary' => $summary,
            ]);
            // Log the change
            $log = new stdClass();
            $log->sectionid = $section->id;
            $log->courseid = $section->course;
            $log->oldsummary = $original;
            $log->newsummary = $summary;
            $log->timecreated = time();
            $DB->insert_record('local_rollover_wizard_sectionlog', $log);
            if (!empty($sectionfilescopied)) {
                $filescopied = array_merge($filescopied, $sectionfilescopied);
            }
            mtrace("✓ Updated section {$section->section} (ID: {$section->id}) in course: {$section->fullname}");
            rebuild_course_cache($section->course, true);
        } else {
            mtrace("- No changes needed for section {$section->section} (ID: {$section->id})");
        }
    }

    // Summary report
    mtrace("\n=== Processing Complete ===");
    mtrace("Sections processed: $processedcount");
    mtrace("Sections updated: $successcount");
    mtrace("Files copied: " . count($filescopied));

    if (!empty($filescopied)) {
        mtrace("\nFiles copied:");
        foreach ($filescopied as $file) {
            mtrace("  - {$file['filename']} ({$file['filesize']} bytes)");
        }
    }
}

/**
 * Parse a file URL to extract components for rollover processing.
 *
 * Handles both @@PLUGINFILE@@ URLs and full pluginfile.php URLs
 * from various contexts and formats used in different rollover generations.
 *
 * @param string $url The URL to parse
 * @return array|false Array with parsed components or false if not a valid file URL
 */
function local_rollover_wizard_parse_file_url($url) {
    if (empty($url)) {
        return false;
    }

    // Handle @@PLUGINFILE@@ URLs.
    if (strpos($url, '@@PLUGINFILE@@/') !== false) {
        $filename = str_replace('@@PLUGINFILE@@/', '', $url);
        $filename = explode('?', $filename)[0]; // Remove query parameters
        $filename = urldecode($filename);

        // Extract just the filename if it contains path components
        $filename = basename($filename);

        return [
            'type' => 'pluginfile_placeholder',
            'filename' => $filename,
            'original_path' => $url,
        ];
    }

    // Handle full pluginfile.php URLs
    if (strpos($url, 'pluginfile.php') !== false) {
        // Pattern to match various pluginfile.php URL formats
        $pattern = '/pluginfile\.php\/(\d+)\/([^\/]+)\/([^\/]+)\/([^\/]*)\/?(.+?)(?:\?.*)?$/i';

        if (preg_match($pattern, $url, $matches)) {
            $contextid = $matches[1];
            $component = $matches[2];
            $filearea = $matches[3];
            $itemid = $matches[4];
            $filename = $matches[5];

            // Handle cases where filename might have additional path components
            $filename = basename($filename);
            $filename = urldecode($filename);

            return [
                'type' => 'pluginfile_full',
                'contextid' => $contextid,
                'component' => $component,
                'filearea' => $filearea,
                'itemid' => $itemid,
                'filename' => $filename,
                'original_path' => $url,
            ];
        }

        // Fallback pattern for simpler URLs
        $pattern = '/pluginfile\.php.*?\/([^\/\?\&"\']+\.[^\/\?\&"\']+)/i';
        if (preg_match($pattern, $url, $matches)) {
            $filename = urldecode($matches[1]);
            $filename = basename($filename);

            return [
                'type' => 'pluginfile_simple',
                'filename' => $filename,
                'original_path' => $url,
            ];
        }
    }

    return false;
}

/**
 * Find source file in various possible locations based on URL information.
 *
 * This function implements a comprehensive search strategy to handle
 * files from different rollover generations and storage patterns.
 *
 * @param file_storage $fs File storage instance
 * @param array $urlinfo Parsed URL information from local_rollover_wizard_parse_file_url
 * @param context_course $sourcecontext Source course context
 * @param stdClass $sourcesection Source section object
 * @return stored_file|false The found file or false if not found
 */
function local_rollover_wizard_find_source_file($fs, $urlinfo, $sourcecontext, $sourcesection) {
    $filename = $urlinfo['filename'];

    // Search strategy 1: Look in source section with section ID as itemid
    $file = $fs->get_file($sourcecontext->id, 'course', 'section', $sourcesection->id, '/', $filename);
    if ($file && !$file->is_directory()) {
        return $file;
    }

    // Search strategy 2: If we have context info from URL, try that exact location first
    if (isset($urlinfo['contextid']) && isset($urlinfo['itemid'])) {
        $file = $fs->get_file(
            $urlinfo['contextid'],
            $urlinfo['component'],
            $urlinfo['filearea'],
            $urlinfo['itemid'],
            '/',
            $filename
        );
        if ($file && !$file->is_directory()) {
            return $file;
        }
    }

    // Search strategy 3: Look for files in the source course context with any itemid
    $files = $fs->get_area_files($sourcecontext->id, 'course', 'section', false, '', false);
    foreach ($files as $file) {
        if ($file->get_filename() === $filename && !$file->is_directory()) {
            return $file;
        }
    }

    // Search strategy 4: Look in user draft areas (for very old files)
    $sql = "SELECT DISTINCT f.contextid, f.itemid
            FROM {files} f
            WHERE f.component = 'user'
                AND f.filearea = 'draft'
                AND f.filename = :filename";
    global $DB;
    $draftfiles = $DB->get_records_sql($sql, ['filename' => $filename]);

    foreach ($draftfiles as $draftfile) {
        $file = $fs->get_file($draftfile->contextid, 'user', 'draft', $draftfile->itemid, '/', $filename);
        if ($file && !$file->is_directory()) {
            return $file;
        }
    }

    return false;
}

/**
 * Validate that a file is accessible in its target context.
 *
 * This function checks if a file exists and is accessible in the target course
 * context, helping to identify broken file references after rollover.
 *
 * @param int $contextid Target context ID
 * @param string $component File component (usually 'course')
 * @param string $filearea File area (usually 'section')
 * @param int $itemid Item ID (usually section ID)
 * @param string $filename Filename to check
 * @return bool True if file is accessible, false otherwise
 */
function local_rollover_wizard_validate_file_access($contextid, $component, $filearea, $itemid, $filename) {
    $fs = get_file_storage();
    $file = $fs->get_file($contextid, $component, $filearea, $itemid, '/', $filename);

    if (!$file || $file->is_directory()) {
        return false;
    }

    // Additional check: verify context exists and is valid
    try {
        $context = \context::instance_by_id($contextid);
        if (!$context) {
            return false;
        }
    } catch (Exception $e) {
        return false;
    }

    return true;
}

/**
 * Fix broken file URLs in existing courses by updating their context and itemid references.
 *
 * This migration function identifies and fixes file URLs that point to incorrect
 * contexts or itemids, ensuring files are accessible after rollover operations.
 *
 * @param int|null $courseid Optional specific course to fix, or null for all courses
 * @return array Report of fixed URLs
 */
function local_rollover_wizard_fix_broken_file_urls($courseid = null) {
    global $DB;

    $report = [
        'sections_processed' => 0,
        'urls_fixed' => 0,
        'errors' => [],
    ];

    $sql = "SELECT cs.id, cs.summary, cs.course, cs.section
            FROM {course_sections} cs";
    $params = [];

    if ($courseid) {
        $sql .= " WHERE cs.course = :courseid AND cs.summary LIKE :summary";
        $params['courseid'] = $courseid;
    } else {
        $sql .= " WHERE cs.summary LIKE :summary";
    }
    $params['summary'] = '%@@PLUGINFILE@@%';

    $sections = $DB->get_records_sql($sql, $params);

    foreach ($sections as $section) {
        $report['sections_processed']++;
        $originalsummary = $section->summary;
        $updatedsummary = $section->summary;

        // Find all @@PLUGINFILE@@ references
        $pattern = '/@@PLUGINFILE@@\/([^"\'\s]+\.[^"\'\s]+)/i';
        preg_match_all($pattern, $section->summary, $matches, PREG_SET_ORDER);

        $coursecontext = \context_course::instance($section->course);

        foreach ($matches as $match) {
            $filename = $match[1];

            // Check if file is accessible in current section
            if (!local_rollover_wizard_validate_file_access(
                $coursecontext->id,
                'course',
                'section',
                $section->id,
                $filename
            )) {
                // File not accessible, try to find and fix it
                $fs = get_file_storage();
                $files = $fs->get_area_files($coursecontext->id, 'course', 'section', false, '', false);

                $fixed = false;
                foreach ($files as $file) {
                    if ($file->get_filename() === $filename) {
                        // Found the file, check if it needs itemid update
                        if ($file->get_itemid() != $section->id) {
                            // Copy to correct itemid
                            $newfilerecord = [
                                'contextid' => $coursecontext->id,
                                'component' => 'course',
                                'filearea' => 'section',
                                'itemid' => $section->id,
                                'filepath' => '/',
                                'filename' => $filename,
                                'timecreated' => time(),
                                'timemodified' => time(),
                            ];

                            try {
                                $fs->create_file_from_storedfile($newfilerecord, $file);
                                $report['urls_fixed']++;
                                $fixed = true;
                                break;
                            } catch (Exception $e) {
                                $report['errors'][] = "Failed to fix file {$filename} in section {$section->id}: " . $e->getMessage();
                            }
                        }
                    }
                }

                if (!$fixed) {
                    $report['errors'][] = "Could not find file {$filename} for section {$section->id} in course {$section->course}";
                }
            }
        }

        // Update section if summary changed
        if ($updatedsummary !== $originalsummary) {
            $DB->update_record('course_sections', (object)[
                'id' => $section->id,
                'summary' => $updatedsummary,
            ]);
        }
    }

    return $report;
}

/**
 * Copy file from source location to target section filearea with enhanced URL replacement.
 *
 * This function finds a file referenced by a pluginfile.php URL and copies it to the
 * appropriate section filearea, then returns the @@PLUGINFILE@@ replacement URL.
 *
 * @param string $originalurl The original pluginfile.php URL
 * @param context_course $targetcontext Target course context
 * @param int $targetsectionid Target section ID
 * @return array Result with status, new URL, and file info
 */
function local_rollover_wizard_copy_file_to_section($originalurl, $targetcontext, $targetsectionid) {
    $fs = get_file_storage();

    // Parse the original URL
    $urlinfo = local_rollover_wizard_parse_file_url($originalurl);
    if (!$urlinfo || empty($urlinfo['filename'])) {
        return [
            'success' => false,
            'error' => 'Could not parse URL',
            'newurl' => $originalurl,
        ];
    }

    $filename = $urlinfo['filename'];

    // Try to find the source file using existing find function
    $sourcesection = new stdClass();
    $sourcesection->id = isset($urlinfo['itemid']) ? $urlinfo['itemid'] : 0;

    $sourcefile = null;

    // If we have context info from URL, try that exact location first
    if (isset($urlinfo['contextid']) && isset($urlinfo['itemid'])) {
        $sourcefile = $fs->get_file(
            $urlinfo['contextid'],
            $urlinfo['component'],
            $urlinfo['filearea'],
            $urlinfo['itemid'],
            '/',
            $filename
        );

        if (!$sourcefile || $sourcefile->is_directory()) {
            $sourcefile = null;
        }
    }

    // If not found, try to find in the target course context (common case)
    if (!$sourcefile) {
        $files = $fs->get_area_files($targetcontext->id, 'course', 'section', false, '', false);
        foreach ($files as $file) {
            if ($file->get_filename() === $filename && !$file->is_directory()) {
                $sourcefile = $file;
                break;
            }
        }
    }

    // If still not found, search across other course contexts
    if (!$sourcefile) {
        global $DB;
        $sql = "SELECT DISTINCT f.contextid, f.component, f.filearea, f.itemid
                FROM {files} f
                WHERE f.filename = :filename
                    AND f.component IN ('course', 'mod_assign', 'mod_page', 'mod_forum', 'mod_quiz')
                    AND f.filesize > 0";

        $filelocations = $DB->get_records_sql($sql, ['filename' => $filename]);

        foreach ($filelocations as $location) {
            $sourcefile = $fs->get_file(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                '/',
                $filename
            );

            if ($sourcefile && !$sourcefile->is_directory()) {
                break;
            }
            $sourcefile = null;
        }
    }

    if (!$sourcefile) {
        return [
            'success' => false,
            'error' => "Source file not found: $filename",
            'newurl' => $originalurl,
        ];
    }

    // Check if file already exists in target location
    $targetfile = $fs->get_file($targetcontext->id, 'course', 'section', $targetsectionid, '/', $filename);

    if (!$targetfile) {
        // Copy file to target section
        $filerecord = [
            'contextid' => $targetcontext->id,
            'component' => 'course',
            'filearea' => 'section',
            'itemid' => $targetsectionid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $sourcefile->get_userid(),
            'author' => $sourcefile->get_author(),
            'license' => $sourcefile->get_license(),
        ];

        try {
            $targetfile = $fs->create_file_from_storedfile($filerecord, $sourcefile);
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to copy file: ' . $e->getMessage(),
                'newurl' => $originalurl,
            ];
        }
    }

    return [
        'success' => true,
        'error' => null,
        'newurl' => "@@PLUGINFILE@@/$filename",
        'fileinfo' => [
            'filename' => $filename,
            'source_context' => $sourcefile->get_contextid(),
            'target_context' => $targetcontext->id,
            'filesize' => $sourcefile->get_filesize(),
        ],
    ];
}
