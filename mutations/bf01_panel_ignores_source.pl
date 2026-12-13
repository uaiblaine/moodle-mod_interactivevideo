# bf01_panel_ignores_source: Offer the Bunny panel and its library tab while Bunny Stream is out of the video sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && self::listed_as_source()~;
    $to = q~~;
}
s/\Q$from\E/$to/;
