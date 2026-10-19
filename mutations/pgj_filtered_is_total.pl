# PGJ_filtered_is_total: recordsFiltered is the population whatever the search and filters.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~} else if (!$this->is_filtered()) {~;
    $to0 = q~} else if (true) {~;
}
s/\Q$from0\E/$to0/;
