# E2_preview_without_viewreport: Refuse preview to a holder of only the report capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            || has_capability('mod/interactivevideo:viewreport', $context)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
