# SK06_restore_raw: A restore keeps the addresses of the backup as they are.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $data->$urlfield = \\mod_interactivevideo\\local\\external_url::clean((string) $data->$urlfield);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
