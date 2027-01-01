# SK02_form_accepts_any_scheme: The activity form accepts an address that is not http(s).
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\external_url::is_refused($data['videourl'])~;
    $to = q~false~;
}
s/\Q$from\E/$to/;
