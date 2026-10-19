# XO_download_ignores_group: a requester who left the group still downloads its export.
BEGIN {
    $from = q~return \interactivevideo_util::resolve_report_group($cm, $context, $groupid) === $groupid;~;
    $to = q~return true;~;
}
s/\Q$from\E/$to/;
