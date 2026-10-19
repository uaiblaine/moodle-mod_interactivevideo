# RTN_upgrade_keeps_tasks: the upgrade leaves the waiting exports, whose class is gone.
BEGIN {
    $from = q~$DB->delete_records('task_adhoc', ['classname' => '\\\\mod_interactivevideo\\\\task\\\\export_report']);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
