# NLF_override_ignores_groups: The XP override reaches a learner in no shared group.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        self::require_user_in_visible_group($context, (int) $userid);
        $contextid~;
    $to = q~        $contextid~;
}
s/\Q$from\E/$to/;
