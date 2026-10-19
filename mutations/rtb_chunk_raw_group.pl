# RTB_chunk_raw_group: the chunk exports the posted group unresolved.
BEGIN {
    $from = q~$groupid = \interactivevideo_util::resolve_report_group($cm, $context, $params['groupid']);~;
    $to = q~$groupid = $params['groupid'];~;
}
s/\Q$from\E/$to/;
