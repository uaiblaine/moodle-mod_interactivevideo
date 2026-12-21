# WA12_summary_of_any_video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$summary || !activity::stores_video((string) ($cm->customdata['videourl'] ?? ''), (string) $summary->guid)) {~;
    $to = q~if (!$summary) {~;
}
s/\Q$from\E/$to/;
