# A_separate_groups_open_to_all: Let a teacher without access to all groups ask a separate-groups report for everyone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($groupmode == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
                throw new \\moodle_exception('notingroup');
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
