# RFH_filter_in_course_context: The report fields are decided in the course context, past an override on the activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        self::require_module_context($context);
        $identity = \core_user\fields::get_identity_fields($context, false);~;
    $to0 = q~        $context = $context->get_course_context(false) ?: $context;
        $identity = \core_user\fields::get_identity_fields($context, false);~;
}
s/\Q$from0\E/$to0/;
