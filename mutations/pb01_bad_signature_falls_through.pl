# PB01_bad_signature_falls_through: A signature that does not verify falls back to the login.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($signed === false) {
                send_file_not_found();
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
