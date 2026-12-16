# VS20_available_throws_through: a source that cannot answer ends the page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $source->available($context);
        } catch (\Throwable $e) {~;
    $to = q~return $source->available($context);
        } catch (\LogicException $e) {~;
}
s/\Q$from\E/$to/;
