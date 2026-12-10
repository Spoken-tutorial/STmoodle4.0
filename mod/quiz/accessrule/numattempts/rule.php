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
 * Implementaton of the quizaccess_numattempts plugin.
 *
 * @package    quizaccess
 * @subpackage numattempts
 * @copyright  2011 The Open University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */


defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/accessrule/accessrulebase.php');


/**
 * A rule controlling the number of attempts allowed.
 *
 * @copyright  2009 Tim Hunt
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quizaccess_numattempts extends quiz_access_rule_base {

    public static function make(quiz $quizobj, $timenow, $canignoretimelimits) {

        if ($quizobj->get_num_attempts_allowed() == 0) {
            return null;
        }

        return new self($quizobj, $timenow);
    }

    public function description() {
        return get_string('attemptsallowedn', 'quizaccess_numattempts', $this->quiz->attempts);
    }

    // Exclude cancelled finished attempts from the attempt limit count
    protected function get_effective_numprevattempts($numprevattempts) {
        global $CFG, $DB, $USER, $SESSION, $mysqli;

        if ($this->quiz->attempts <= 0 || $numprevattempts <= 0) {
            return $numprevattempts;
        }

        if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
            include_once($CFG->dirroot . '/mod/quiz/spoken-config.php');
        }

        $cancelledids = array();
        if (!empty($mysqli) && $mysqli instanceof mysqli) {
            $userid = (int)$USER->id;
            $quizid = (int)$this->quiz->id;
            $currenttestid = !empty($SESSION->test_id) ? (int)$SESSION->test_id : 0;

            $sql = "SELECT mdlattempt_id FROM events_testattendance
                    WHERE mdluser_id = ? AND mdlquiz_id = ?
                      AND is_cancel = 1 AND mdlattempt_id > 0
                      AND (? = 0 OR test_id != ?)";
            $stmt = $mysqli->prepare($sql);
            if ($stmt) {
                $stmt->bind_param("iiii", $userid, $quizid, $currenttestid, $currenttestid);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    $cancelledids[(int)$row['mdlattempt_id']] = true;
                }
                $stmt->close();
            }
        }

        if (empty($cancelledids)) {
            return $numprevattempts;
        }

        $attempts = $DB->get_records(
            'quiz_attempts',
            array(
                'quiz' => $this->quiz->id,
                'userid' => $USER->id,
                'state' => 'finished',
                'preview' => 0,
            ),
            '',
            'id'
        );

        $cancelledcount = 0;
        foreach ($attempts as $attempt) {
            if (isset($cancelledids[(int)$attempt->id])) {
                $cancelledcount++;
            }
        }

        return max(0, $numprevattempts - $cancelledcount);
    }

    public function prevent_new_attempt($numprevattempts, $lastattempt) {
        $effective_numprev = $this->get_effective_numprevattempts($numprevattempts);
        if ($effective_numprev >= $this->quiz->attempts) {
            return get_string('nomoreattempts', 'quiz');
        }
        return false;
    }

    public function is_finished($numprevattempts, $lastattempt) {
        $effective_numprev = $this->get_effective_numprevattempts($numprevattempts);
        return $effective_numprev >= $this->quiz->attempts;
    }
}
