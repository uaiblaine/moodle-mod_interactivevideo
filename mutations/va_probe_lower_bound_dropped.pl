# VA_probe_lower_bound_dropped: The window probe is bounded by the tie-break predicates alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~"$timecolumn >= :fromtlow AND $timecolumn <= :totlow
             AND (~;
    $to = q~"(~;
}
s/\Q$from\E/$to/;
