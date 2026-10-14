# UC_empty_filter_is_everything: An empty instance list falls through to the queries.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (is_array($options['instanceids']) && empty($options['instanceids'])) {
            return $summary;
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
