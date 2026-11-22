# STF_migration_drops_retry: The migration loses the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $store->save_retry_list($list);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
