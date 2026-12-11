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
 * Defines the event observers for the OCE enrollment plugin.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [

    // Clear a deleted course's mappings and roster metadata.
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\enrol_oce\observer::course_deleted',
    ],

    // Remove the prefix mappings to a deleted course category.
    [
        'eventname' => '\core\event\course_category_deleted',
        'callback' => '\enrol_oce\observer::course_category_deleted',
    ],

    // Remove a deleted user's learner and roster metadata.
    [
        'eventname' => '\core\event\user_deleted',
        'callback' => '\enrol_oce\observer::user_deleted',
    ],
];
