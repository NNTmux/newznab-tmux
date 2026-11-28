# Categorization

## Categorizers see normalized names

`CategorizationPipeline::categorize()` passes every name through `ObfuscatedSubjectExtractor::extract()` before the pipes run. Dots and underscores become spaces, so a categorizer gets `CAWB 082 1080p`, never `CAWB.082.1080p`. Hyphens survive.

- A pattern that separates tokens must accept a space: `[ ._-]`, not `[.-]`.
- `XxxCategorizationTest::runPipeline()` builds the `ReleaseContext` itself and skips the extractor. Test a name both as posted and after `extract()`, as `test_product_codes_in_adult_groups_are_jav_as_posted_and_as_the_pipeline_normalizes_them` does.

## JAV product codes

`XxxCategorizer::checkJav()` accepts a product code in two ways:

- A label from `JAV_LABELS`, in any group: `LABEL-123` anywhere in the name, or `LABEL.123` / `LABEL 123` at the start.
- Any label, only when `ReleaseContext::isAdultGroup()` is true and the name starts with the code and carries no full date (dated names are western site clips).

`JAV_LABELS` takes no everyday words, names or two-letter labels (`START`, `LOVE`, `CLUB`, `LULU`, `JUL`): outside the adult groups they would match mainstream titles. The adult-group rule already covers them where they are posted. A year (`19xx`/`20xx`) is never a code number.
