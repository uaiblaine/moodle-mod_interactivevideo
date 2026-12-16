# S313_modinfo_without_the_source.
BEGIN {
    $from = q~$address = \mod_interactivevideo\local\videosource\dispatch::image_url(~;
    $to = q~$address = (static function (...$unused) { return null; })(~;
}
s/\Q$from\E/$to/;
