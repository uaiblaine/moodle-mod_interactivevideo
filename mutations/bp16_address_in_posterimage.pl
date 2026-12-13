# bp16_address_in_posterimage: Put the library address in customdata posterimage, where the forms save it back.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~external_url::clean((string) $interactive->posterimage);~;
    $to = q~external_url::clean(\mod_interactivevideo\local\bunnystream::poster_or_library_thumbnail((string) $interactive->posterimage, (int) $coursemodule->id, (string) $interactive->videourl));~;
}
s/\Q$from\E/$to/;
