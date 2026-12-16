# S310_restore_not_told.
BEGIN {
    $from = q~\mod_interactivevideo\local\videosource\dispatch::restored(~;
    $to = q~(static function (...$unused) {})(~;
}
s/\Q$from\E/$to/;
