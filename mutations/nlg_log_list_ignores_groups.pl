# NLG_log_list_ignores_groups: A list of logs is read for any learner.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::require_user_in_visible_group($context, (int) $userid);
        }
        return array_values($userids);~;
    $to = q~        }
        return array_values($userids);~;
}
s/\Q$from\E/$to/;
