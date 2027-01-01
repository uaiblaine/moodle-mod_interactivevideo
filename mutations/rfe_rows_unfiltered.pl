# RFE_rows_unfiltered: The rows of both table modes carry every report field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~report_field_visibility::filter(self::report_fields($module), $identitycontext);~;
    $to0 = q~self::report_fields($module);~;
}
s/\Q$from0\E/$to0/;
