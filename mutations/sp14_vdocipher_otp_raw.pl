# SP14_vdocipher_otp_raw: the one-time password goes into the player address unencoded.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~otp=${encodeURIComponent(this.otp)}~;
    $to = q~otp=${this.otp}~;
}
s/\Q$from\E/$to/;
