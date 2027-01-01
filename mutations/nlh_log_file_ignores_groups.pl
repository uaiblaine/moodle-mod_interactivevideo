# NLH_log_file_ignores_groups: A learner's attached file is served across separate groups.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        && \mod_interactivevideo\local\group_visibility::user_visible($context, (int) $log->userid)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
