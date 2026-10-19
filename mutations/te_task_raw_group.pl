# TE_task_raw_group: the task exports the queued group unresolved.
BEGIN {
    $from = q~$groupid = \interactivevideo_util::resolve_report_group($cminfo, $context, (int) ($data->groupid ?? 0));~;
    $to = q~$groupid = (int) ($data->groupid ?? 0);~;
}
s/\Q$from\E/$to/;
