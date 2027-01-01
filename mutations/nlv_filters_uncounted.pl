# NLV_filters_uncounted: The report takes any number of filters.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $this->require_filter_count(count($filters));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
