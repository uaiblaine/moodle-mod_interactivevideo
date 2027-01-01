# FX_malformed_location_thrown: a Location Guzzle cannot parse escapes as an exception.
# The catch is retargeted at an unrelated class; \LogicException would still catch it, as InvalidArgumentException extends it.
BEGIN {
    $from = q~catch (\InvalidArgumentException $e)~;
    $to = q~catch (\RuntimeException $e)~;
}
s/\Q$from\E/$to/;
