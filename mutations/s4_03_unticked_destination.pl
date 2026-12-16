# S403_unticked_destination.
BEGIN {
    $from = q~if (registry::is_ticked($type) && self::module($source) !== null) {~;
    $to = q~if (self::module($source) !== null) {~;
}
s/\Q$from\E/$to/;
