# XK_endpoint_raw_group: the endpoint exports the posted group unresolved.
BEGIN {
    $from = q~$groupid = interactivevideo_util::resolve_report_group($cm, $context, $groupid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
