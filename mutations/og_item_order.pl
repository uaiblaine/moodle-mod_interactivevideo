# OG_ITEM_ORDER: the outcome grade items keep the order the database returns them in.
BEGIN {
    $from = q~            usort($items, fn(\grade_item $a, \grade_item $b): int => (int) $a->itemnumber <=> (int) $b->itemnumber);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
