# VS55_each_callback_uncaught: the callback asked alone is not caught.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} catch (\Throwable $e) {
                debugging("mod_interactivevideo ignores the video sources of~;
    $to = q~} catch (\LogicException $e) {
                debugging("mod_interactivevideo ignores the video sources of~;
}
s/\Q$from\E/$to/;
