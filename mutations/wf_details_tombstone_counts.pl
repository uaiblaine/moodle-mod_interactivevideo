# WF_details_tombstone_counts: A tombstone that carries a completion time reads as a completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!empty($detail->deleted)) {
            return false;
        }~;
    $to = q~        if (false) {
            return false;
        }~;
}
s/\Q$from\E/$to/;
