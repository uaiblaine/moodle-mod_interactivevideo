# SL_log_file_capability_only: a learner's log file is read by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::is_staff($context, 'mod/interactivevideo:viewreport')
        && ~;
    $to = q~        has_capability('mod/interactivevideo:viewreport', $context)
        && ~;
}
s/\Q$from\E/$to/;
