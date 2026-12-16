# VS07_stale_type_of_a_file: an uploaded file answers the type left in the row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'type' => $isurl ? (string) $instance->type : 'html5video',~;
    $to = q~'type' => (string) $instance->type,~;
}
s/\Q$from\E/$to/;
