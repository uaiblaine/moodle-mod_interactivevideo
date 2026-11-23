# EDA_CAPTIONS_CACHE_STATIC: the captions manifest cache keeps a copy in the process again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    'embeddedcaptions' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
~;
    $to = q~    'embeddedcaptions' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
~;
}
s/\Q$from\E/$to/;
