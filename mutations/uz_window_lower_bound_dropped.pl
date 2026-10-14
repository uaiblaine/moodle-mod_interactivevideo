# UZ_window_lower_bound_dropped: The window read starts its index scan at the head.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~WHERE $timecolumn >= :aftertlow
                    AND (~;
    $to = q~WHERE (~;
}
s/\Q$from\E/$to/;
