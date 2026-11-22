# WJ_details_with_log_row_counts: A detail with hasDetails, whose completion wrote a log row, is weighed too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!empty($detail->hasDetails)) {
            return false;
        }~;
    $to = q~        if (false) {
            return false;
        }~;
}
s/\Q$from\E/$to/;
