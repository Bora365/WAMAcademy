<?php
// This file is part of Moodle - http://moodle.org/
//
// WAM Akademi — admin tanım tabloları.

require_once(__DIR__ . '/../../config.php');

require_login();

$system = context_system::instance();
$PAGE->set_context($system);

if (local_wamakademi_switched_roleid() || !is_siteadmin()) {
    throw new moodle_exception('definitionsnoperm', 'local_wamakademi');
}

$table = optional_param('table', '', PARAM_ALPHA);
if ($table !== '' && $table !== 'department') {
    throw new moodle_exception('definitionsnotfound', 'local_wamakademi');
}

$indexurl = new moodle_url('/local/wamakademi/definitions.php');
$depturl = new moodle_url('/local/wamakademi/definitions.php', ['table' => 'department']);
$editid = optional_param('edit', 0, PARAM_INT);

$PAGE->set_url($table === 'department' ? $depturl : $indexurl);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('definitionstitle', 'local_wamakademi'));
$PAGE->set_heading('');
$PAGE->add_body_class('wam-report-body');
$PAGE->requires->css(local_wamakademi_asset_url('/local/wamakademi/css/wam-definitions.css'));
$PAGE->requires->css(local_wamakademi_asset_url('/local/wamakademi/css/wam-report.css'));

\local_wamakademi\departments::ensure();

$error = '';
$form = [
    'editing' => false,
    'id' => 0,
    'name' => '',
    'idnumber' => '',
];

if ($table === 'department' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    $id = optional_param('id', 0, PARAM_INT);
    $name = optional_param('name', '', PARAM_TEXT);
    $code = optional_param('code', '', PARAM_RAW_TRIMMED);
    try {
        if ($action === 'create') {
            \local_wamakademi\departments::create_department($name, $code);
            redirect(new moodle_url($depturl, ['notice' => 'added']));
        } else if ($action === 'update') {
            \local_wamakademi\departments::update_department($id, $name, $code);
            redirect(new moodle_url($depturl, ['notice' => 'updated']));
        } else if ($action === 'delete') {
            \local_wamakademi\departments::delete_department($id);
            redirect(new moodle_url($depturl, ['notice' => 'deleted']));
        } else if ($action === 'move') {
            $dir = required_param('dir', PARAM_ALPHA);
            if ($dir !== 'up' && $dir !== 'down') {
                throw new moodle_exception('invalidrequest', 'error');
            }
            \local_wamakademi\departments::move_department($id, $dir === 'up');
            redirect(new moodle_url($depturl, ['notice' => 'moved']));
        } else {
            throw new moodle_exception('invalidrequest', 'error');
        }
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
        $form = [
            'editing' => $action === 'update',
            'id' => $id,
            'name' => $name,
            'idnumber' => $code,
        ];
        if ($form['editing']) {
            $editid = $id;
        }
    }
}

$noticemap = [
    'added' => 'definitionsadded',
    'updated' => 'definitionsupdated',
    'deleted' => 'definitionsdeleted',
    'moved' => 'definitionsmoved',
];
$noticekey = optional_param('notice', '', PARAM_ALPHA);
$success = isset($noticemap[$noticekey]) ? get_string($noticemap[$noticekey], 'local_wamakademi') : '';

$departments = \local_wamakademi\departments::list_departments();

if ($table === 'department' && $editid && !$form['editing']) {
    foreach ($departments as $row) {
        if ($row['id'] === $editid) {
            $form = [
                'editing' => true,
                'id' => $row['id'],
                'name' => $row['name'],
                'idnumber' => $row['idnumber'],
            ];
            break;
        }
    }
    if (!$form['editing']) {
        $error = get_string('definitionsnotfound', 'local_wamakademi');
    }
}

$rows = [];
$last = count($departments) - 1;
foreach ($departments as $index => $row) {
    $rows[] = $row + [
        'canmoveup' => $index > 0,
        'canmovedown' => $index < $last,
        'iscurrent' => $form['editing'] && $row['id'] === (int)$form['id'],
        'editurl' => (new moodle_url($depturl, ['edit' => $row['id']]))->out(false),
        'deleteconfirm' => get_string('definitionsdeleteconfirm', 'local_wamakademi', $row['name']),
    ];
}

$templatecontext = [
    'title' => get_string('definitionstitle', 'local_wamakademi'),
    'error' => $error,
    'success' => $success,
    'sesskey' => sesskey(),
    'actionurl' => $depturl->out(false),
    'index' => $table === '',
    'department' => $table === 'department',
    'tables' => [[
        'title' => get_string('department', 'local_wamakademi'),
        'description' => get_string('definitionsdepartmentdesc', 'local_wamakademi'),
        'countlabel' => get_string('definitionscount', 'local_wamakademi', count($departments)),
        'url' => $depturl->out(false),
    ]],
    'form' => $form + [
        'heading' => get_string($form['editing'] ? 'definitionsedit' : 'definitionsadd', 'local_wamakademi'),
        'action' => $form['editing'] ? 'update' : 'create',
    ],
    'indexurl' => $indexurl->out(false),
    'cancelurl' => $depturl->out(false),
    'rows' => $rows,
    'hasrows' => !empty($rows),
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_wamakademi/definitions', $templatecontext);
echo $OUTPUT->footer();
