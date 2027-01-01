# NLR_guest_first_save_breaks: The guest branch reads the seeded empty list as one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if (!is_array($cdetails)) {
                    $cdetails = [];
                }
                // Remove~;
    $to = q~                // Remove~;
}
s/\Q$from\E/$to/;
