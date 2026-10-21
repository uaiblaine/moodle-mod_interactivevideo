# EMD_report_field_ignored: Email as a report field is hidden from a viewer without identity fields.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        return in_array('email', $reportfields, true)
            || in_array(~;
    $to0 = q~        return in_array(~;
}
s/\Q$from0\E/$to0/;
