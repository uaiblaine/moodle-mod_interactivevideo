# NLD_user_access_ignores_groups: Another learner's data is reached by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::require_user_in_visible_group($context, (int) $userid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
