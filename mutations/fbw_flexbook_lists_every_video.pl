# fbw_flexbook_lists_every_video
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'annotationid' => $cm->instance, ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
