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
 * Copy question images (@@PLUGINFILE@@) between questions or across courses.
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../config.php');
require_once($CFG->libdir . '/clilib.php');

$usage = "Copy question files (e.g. @@PLUGINFILE@@ images) between questions or across courses.

Usage:
  1) Single question pair:
     php scripts/copy_question_images.php --source-question=<id> --target-question=<id> [options]

  2) Entire course (matches questions by name, or by @@PLUGINFILE@@ filename fallback):
     php scripts/copy_question_images.php --source-course=<id> --target-course=<id> [options]

Options:
  -s, --source-question=<id>   Source question ID (mdl_question.id).
  -t, --target-question=<id>   Target question ID (mdl_question.id).
      --source-course=<id>     Source course ID (mdl_course.id).
      --target-course=<id>     Target course ID (mdl_course.id).
  -f, --filearea=<name>        Question filearea(s) to copy, comma-separated or 'all'.
                               (default: questiontext)
  -l, --limit=<n>              Max number of questions to process in course mode (0 = unlimited).
  -d, --dry-run                Preview files that would be copied without writing changes.
  -h, --help                   Print this help message.

Examples:
  php scripts/copy_question_images.php --source-question=7763 --target-question=21866 --dry-run
  php scripts/copy_question_images.php --source-course=74 --target-course=128 --dry-run
  php scripts/copy_question_images.php --source-course=74 --target-course=128 --limit=1
";

[$options, $unrecognized] = cli_get_params(
    [
        'source-question' => null,
        'target-question' => null,
        'source-course'   => null,
        'target-course'   => null,
        'filearea'        => 'questiontext',
        'limit'           => 0,
        'dry-run'         => false,
        'help'            => false,
    ],
    [
        's' => 'source-question',
        't' => 'target-question',
        'f' => 'filearea',
        'l' => 'limit',
        'd' => 'dry-run',
        'h' => 'help',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

$hasquestionpair = ($options['source-question'] !== null || $options['target-question'] !== null);
$hascoursepair = ($options['source-course'] !== null || $options['target-course'] !== null);

if ($options['help'] || (!$hasquestionpair && !$hascoursepair)) {
    echo $usage;
    exit($options['help'] ? 0 : 1);
}

if ($hasquestionpair && $hascoursepair) {
    cli_error('Use either --source-question/--target-question OR --source-course/--target-course, not both.');
}

$dryrun = (bool)$options['dry-run'];
$limit = max(0, (int)$options['limit']);

$fileareaparam = trim((string)$options['filearea']);
if ($fileareaparam === '' || $fileareaparam === 'all') {
    $fileareas = ['questiontext', 'generalfeedback'];
} else {
    $fileareas = array_filter(array_map('trim', explode(',', $fileareaparam)));
}

// Look up a question's contextid and text.
function get_question_context_info(moodle_database $db, int $questionid) {
    $sql = "SELECT q.id, q.name, q.questiontext, qc.contextid
              FROM {question} q
              JOIN {question_versions} qv ON qv.questionid = q.id
              JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
             WHERE q.id = :questionid";
    return $db->get_record_sql($sql, ['questionid' => $questionid]);
}

// Fetch all questions in a course's question bank.
function get_course_questions(moodle_database $db, int $courseid): array {
    $sql = "SELECT q.id, q.name, q.questiontext, qc.contextid
              FROM {course} c
              JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :contextlevel
              JOIN {question_categories} qc ON qc.contextid = ctx.id
              JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id
              JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
              JOIN {question} q ON q.id = qv.questionid
             WHERE c.id = :courseid
             ORDER BY q.id ASC";
    return $db->get_records_sql($sql, ['contextlevel' => CONTEXT_COURSE, 'courseid' => $courseid]);
}

// Copy files in the given fileareas from source question to target question.
function copy_files_between_questions(
    file_storage $fs,
    stdClass $sourceinfo,
    stdClass $targetinfo,
    array $fileareas,
    bool $dryrun
): array {
    $found = 0;
    $copied = 0;
    $skipped = 0;

    foreach ($fileareas as $filearea) {
        $files = $fs->get_area_files(
            (int)$sourceinfo->contextid,
            'question',
            $filearea,
            (int)$sourceinfo->id,
            'id',
            false
        );

        foreach ($files as $sourcefile) {
            $found++;
            $filepath = $sourcefile->get_filepath();
            $filename = $sourcefile->get_filename();

            if ($fs->file_exists((int)$targetinfo->contextid, 'question', $filearea, (int)$targetinfo->id, $filepath, $filename)) {
                echo "  [SKIP] {$filearea}: {$filepath}{$filename} (already exists on target)\n";
                $skipped++;
                continue;
            }

            if ($dryrun) {
                echo "  [DRY-RUN] Would copy {$filearea}: {$filepath}{$filename} (contenthash={$sourcefile->get_contenthash()})\n";
                $copied++;
                continue;
            }

            $fs->create_file_from_storedfile([
                'contextid' => (int)$targetinfo->contextid,
                'component' => 'question',
                'filearea'  => $filearea,
                'itemid'    => (int)$targetinfo->id,
                'filepath'  => $filepath,
                'filename'  => $filename,
            ], $sourcefile);

            echo "  [COPIED] {$filearea}: {$filepath}{$filename}\n";
            $copied++;
        }
    }

    return ['found' => $found, 'copied' => $copied, 'skipped' => $skipped];
}

$fs = get_file_storage();
if ($dryrun) {
    echo "Mode: DRY RUN (no changes will be written)\n";
}

if ($hasquestionpair) {
    if ($options['source-question'] === null || $options['target-question'] === null) {
        cli_error('Both --source-question and --target-question are required.');
    }

    $sourcequestionid = (int)$options['source-question'];
    $targetquestionid = (int)$options['target-question'];

    if ($sourcequestionid <= 0 || $targetquestionid <= 0) {
        cli_error('Both --source-question and --target-question must be positive integers.');
    }
    if ($sourcequestionid === $targetquestionid) {
        cli_error('Source and target question IDs must be different.');
    }

    $sourceinfo = get_question_context_info($DB, $sourcequestionid);
    if (!$sourceinfo) {
        cli_error("Source question ID {$sourcequestionid} not found.");
    }

    $targetinfo = get_question_context_info($DB, $targetquestionid);
    if (!$targetinfo) {
        cli_error("Target question ID {$targetquestionid} not found.");
    }

    echo "Source: question {$sourceinfo->id} ({$sourceinfo->name}), contextid={$sourceinfo->contextid}\n";
    echo "Target: question {$targetinfo->id} ({$targetinfo->name}), contextid={$targetinfo->contextid}\n";

    $stats = copy_files_between_questions($fs, $sourceinfo, $targetinfo, $fileareas, $dryrun);
    echo "Done. Found={$stats['found']}, " . ($dryrun ? 'WouldCopy' : 'Copied') . "={$stats['copied']}, Skipped={$stats['skipped']}\n";
    exit(0);
}

// Course-wide mode.
if ($options['source-course'] === null || $options['target-course'] === null) {
    cli_error('Both --source-course and --target-course are required.');
}

$sourcecourseid = (int)$options['source-course'];
$targetcourseid = (int)$options['target-course'];

if ($sourcecourseid <= 0 || $targetcourseid <= 0) {
    cli_error('Both --source-course and --target-course must be positive integers.');
}
if ($sourcecourseid === $targetcourseid) {
    cli_error('Source and target course IDs must be different.');
}

$sourcequestions = get_course_questions($DB, $sourcecourseid);
if (empty($sourcequestions)) {
    cli_error("No questions found in source course {$sourcecourseid}.");
}

$targetquestions = get_course_questions($DB, $targetcourseid);
if (empty($targetquestions)) {
    cli_error("No questions found in target course {$targetcourseid}.");
}

// Index target questions by name for fast matching.
$targetbyname = [];
foreach ($targetquestions as $tq) {
    $targetbyname[$tq->name][] = $tq;
}

echo "Source course {$sourcecourseid}: " . count($sourcequestions) . " questions\n";
echo "Target course {$targetcourseid}: " . count($targetquestions) . " questions\n";

$totalfound = 0;
$totalcopied = 0;
$totalskipped = 0;
$matchedquestions = 0;
$unmatched = 0;

foreach ($sourcequestions as $sq) {
    if ($limit > 0 && $matchedquestions >= $limit) {
        break;
    }

    // Skip questions without attached files.
    $sourcefiles = [];
    foreach ($fileareas as $area) {
        foreach ($fs->get_area_files((int)$sq->contextid, 'question', $area, (int)$sq->id, 'id', false) as $f) {
            $sourcefiles[] = $f;
        }
    }
    if (empty($sourcefiles)) {
        continue;
    }

    $targetinfo = null;
    $matchreason = '';

    // Match by exact question name first, then by @@PLUGINFILE@@ filename.
    if (isset($targetbyname[$sq->name]) && count($targetbyname[$sq->name]) === 1) {
        $targetinfo = $targetbyname[$sq->name][0];
        $matchreason = 'name';
    } else {
        // Fallback: match @@PLUGINFILE@@/<filename> in target questiontext.
        $candidates = [];
        foreach ($sourcefiles as $sf) {
            $token = '@@PLUGINFILE@@/' . $sf->get_filename();
            foreach ($targetquestions as $tq) {
                if (strpos($tq->questiontext, $token) !== false) {
                    $candidates[$tq->id] = $tq;
                }
            }
        }
        if (count($candidates) === 1) {
            $targetinfo = reset($candidates);
            $matchreason = '@@PLUGINFILE@@';
        }
    }

    if (!$targetinfo) {
        echo "[UNMATCHED] Source question {$sq->id} ({$sq->name}) has " . count($sourcefiles) . " file(s) but no unique target match.\n";
        $unmatched++;
        continue;
    }

    $matchedquestions++;
    echo "Matched ({$matchreason}): source {$sq->id} ({$sq->name}) -> target {$targetinfo->id} ({$targetinfo->name})\n";
    $stats = copy_files_between_questions($fs, $sq, $targetinfo, $fileareas, $dryrun);
    $totalfound += $stats['found'];
    $totalcopied += $stats['copied'];
    $totalskipped += $stats['skipped'];
}

echo "Done. MatchedQuestions={$matchedquestions}, Unmatched={$unmatched}, Found={$totalfound}, "
    . ($dryrun ? 'WouldCopy' : 'Copied') . "={$totalcopied}, Skipped={$totalskipped}\n";
