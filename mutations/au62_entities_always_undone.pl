# AU62_ENTITIES_ALWAYS_UNDONE: an import undoes the entities the author wrote.
BEGIN {
    $from = q~(int) ($first->packversion ?? 1) < 2 && ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
