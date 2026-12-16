# VS15_throwing_source_breaks_the_page: one source that throws ends the collection.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} catch (\Throwable $e) {
                $problem = $e->getMessage();~;
    $to = q~} catch (\LogicException $e) {
                $problem = $e->getMessage();~;
}
s/\Q$from\E/$to/;
