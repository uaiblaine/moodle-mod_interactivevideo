# UP14_task_loads_no_utility_class: a task that starts from learner_results finds no interactivevideo_util.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $rows = ~;
    $to = q~        $rows = ~;
}
s/\Q$from\E/$to/;
