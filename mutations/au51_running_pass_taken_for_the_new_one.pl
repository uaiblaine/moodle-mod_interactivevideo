# AU51_RUNNING_PASS_TAKEN_FOR_THE_NEW_ONE: the task of a rating pass does not say when it is due.
BEGIN {
    $from = q~$task->set_custom_data($data);~;
    $to = q~$task->set_custom_data(array_diff_key($data, ['due' => true]));~;
}
s/\Q$from\E/$to/;
