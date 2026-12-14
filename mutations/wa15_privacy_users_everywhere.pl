BEGIN {
    $from = q~            recorder::delete_for_users($userids, [(int) $context->instanceid]);~;
    $to = q~            recorder::delete_for_users($userids);~;
}
s/\Q$from\E/$to/;
