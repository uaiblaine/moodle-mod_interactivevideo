# EMD_report_field_grants_email: Email as a report field reaches a viewer without identity fields again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        return in_array('email', \core_user\fields::get_identity_fields($context, false), true);~;
    $to0 = q~        return in_array('email', self::report_fields(), true)
            || in_array('email', \core_user\fields::get_identity_fields($context, false), true);~;
}
s/\Q$from0\E/$to0/;
