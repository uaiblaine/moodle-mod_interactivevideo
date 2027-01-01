# RFF_header_unfiltered: The table header lists every report field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        $fields = \mod_interactivevideo\local\report_field_visibility::filter($fields, $context);
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
