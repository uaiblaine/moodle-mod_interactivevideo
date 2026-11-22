# ECX_LAST_RUN_RETRIES_MEASURE: a binary gone while measuring fails the last run too, leaving the upload processing.
BEGIN {
    $from = q~                } catch (\moodle_exception $e) {
                    if ($lastrun && $e->errorcode === 'ffprobemissing') {~;
    $to = q~                } catch (\moodle_exception $e) {
                    if (false) {~;
}
s/\Q$from\E/$to/;
