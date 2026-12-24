# WA12_summary_of_any_video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!activity::stores_video($videourl, (string) $summary->guid)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
