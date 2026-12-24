# AU47_BATCH_RESOLVED_BY_A_DELETED_ROW: a batch is resolved by its first id, deleted or not.
BEGIN {
    $from = q~reset($existing) ?: reset($recordids)~;
    $to = q~reset($recordids)~;
}
s/\Q$from\E/$to/;
