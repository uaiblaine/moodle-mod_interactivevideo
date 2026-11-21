# FX_malformed_location_thrown: a Location Guzzle cannot parse escapes as an exception.
BEGIN {
    $from = q~catch (\InvalidArgumentException $e)~;
    $to = q~catch (\LogicException $e)~;
}
s/\Q$from\E/$to/;
