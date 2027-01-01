# NLA_clear_any_activitys_item: A clear takes an interaction of any activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$DB->record_exists('interactivevideo_items', ['id' => $itemid, 'annotationid' => $completion->cmid])) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
