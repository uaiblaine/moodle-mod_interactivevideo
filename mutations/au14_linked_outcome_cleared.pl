# AU14_LINKED_OUTCOME_CLEARED: an outcome another interaction still names loses its ratings.
BEGIN {
    $from = q~$outcomeids = array_diff(array_map('intval', $outcomeids), self::mapped_outcome_ids($items));~;
    $to = q~~;
}
s/\Q$from\E/$to/;
