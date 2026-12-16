# S407_failing_panel_kills_the_form.
BEGIN {
    $from = q~} catch (\Throwable $e) {
            self::report($source, $e);
            return null;
        }
        // The holder~;
    $to = q~} catch (\coding_exception $e) {
            self::report($source, $e);
            return null;
        }
        // The holder~;
}
s/\Q$from\E/$to/;
