# R06_poster_stored_raw: quicksettings stores the posted poster address as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\external_url::clean((string) $fromform->posterimage)~;
    $to = q~$fromform->posterimage~;
}
s/\Q$from\E/$to/;
