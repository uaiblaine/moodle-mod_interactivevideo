# SU_log_list_capability_only: other learners' logs are listed by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!\\mod_interactivevideo\\local\\coursestaff::is_staff($context, 'mod/interactivevideo:viewreport')) {~;
    $to = q~        if (!has_capability('mod/interactivevideo:viewreport', $context)) {~;
}
s/\Q$from\E/$to/;
