# AU45_BATCH_DELETION_DERIVES_AT_THE_END: a batch deletion writes the grades once every row is gone.
BEGIN {
    $from = q~foreach (array_unique(array_map('intval', $userids)) as $userid) {~;
    $to = q~foreach ($recordid === array_key_last($owners) ? array_unique(array_merge($userids, $owners)) : [] as $userid) {~;
}
s/\Q$from\E/$to/;
