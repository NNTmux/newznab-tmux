//! Pure (I/O free) parts of the binaries pipeline:
//! `App\Services\Binaries\HeaderParser`, `PartHandler::validationError()` and
//! `App\Support\SubjectFileCounter`. Network and database stages build on these.

pub mod file_counter;
pub mod header;
