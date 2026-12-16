# VS06_stale_url_of_a_file: an uploaded file answers the URL left in the row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'videourl' => $isurl ? (string) $instance->videourl : '',~;
    $to = q~'videourl' => (string) $instance->videourl,~;
}
s/\Q$from\E/$to/;
