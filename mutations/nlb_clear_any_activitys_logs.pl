# NLB_clear_any_activitys_logs: A clear reads and deletes the learner's log rows of every activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$logconditions = ['userid' => $userid, 'cmid' => $completion->cmid, 'annotationid' => $itemid];~;
    $to = q~$logconditions = ['userid' => $userid, 'annotationid' => $itemid];~;
}
s/\Q$from\E/$to/;
