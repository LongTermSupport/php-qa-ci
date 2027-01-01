# phpqaciRepo.functionStatic

No function or method declares a `static` variable. Its value lasts as long as the process, so a
second run in the same process (a test, or a tool called twice) answers from the first.

## Correct construction

Hold the state in a local of the method that runs once, and pass it to what needs it:

```php
$checked = [];
foreach ($links as $link) {
    self::check($link, $checked); // array &$checked
}
```
