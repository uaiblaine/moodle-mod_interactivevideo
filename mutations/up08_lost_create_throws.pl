# UP08_lost_create_throws: the request that lost the race fails.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } catch (\dml_write_exception $e) {
            $record = self::read_from_primary(~;
    $to = q~        } catch (\dml_write_exception $e) {
            throw $e;
            $record = self::read_from_primary(~;
}
s/\Q$from\E/$to/;
