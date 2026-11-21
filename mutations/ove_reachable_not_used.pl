# OVE_reachable_not_used: the interaction count reads the raw cached items.
BEGIN {
    $from = q~\interactivevideo_util::get_reachable_gradable_items(
            $cm->instance,
            $cm->context->id,
            (object) ['starttime' => $starttime, 'endtime' => $endtime]
        )~;
    $to = q~\interactivevideo_util::get_cached_items($cm->instance)~;
}
s/\Q$from\E/$to/;
