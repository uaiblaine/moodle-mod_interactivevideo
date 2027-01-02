# OWNCLEAR_missing_item_leaks: a missing interaction id escapes the own clear as a missing-record error.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } catch (\dml_missing_record_exception $e) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');~;
    $to = q~        } catch (\coding_exception $e) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');~;
}
s/\Q$from\E/$to/;
