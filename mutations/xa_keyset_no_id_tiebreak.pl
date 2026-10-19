# XA_keyset_no_id_tiebreak: a chunk that ends inside equal names skips the rest of them.
BEGIN {
    $from = q~AND u.id > :exid))~;
    $to = q~AND u.id > :exid AND 1 = 0))~;
}
s/\Q$from\E/$to/;
