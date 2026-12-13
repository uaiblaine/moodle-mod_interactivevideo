# bp12_session_held: Keep the session open while the image redirect is answered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\core\session\manager::write_close();~;
    $to = q~~;
}
s/\Q$from\E/$to/;
