# VS66_callback_class_loaded_outside_the_try: the callback's class is loaded before the try.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $hook = new video_sources();
            try {~;
    $to = q~            $hook = new video_sources();
            class_exists(explode('::', $callback)[0]);
            try {~;
}
s/\Q$from\E/$to/;
