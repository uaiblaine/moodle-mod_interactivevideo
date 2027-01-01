# NLE_record_ignores_groups: A deletion reaches the record of a learner in no shared group.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        self::require_user_in_visible_group($context, (int) $record->userid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
