# NLI_log_list_action_skips_rule: The action lists the posted learners unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$userids = interactivevideo_util::resolve_log_userids($modulecontext, $userids);~;
    $to = q~$userids = array_values($userids);~;
}
s/\Q$from\E/$to/;
