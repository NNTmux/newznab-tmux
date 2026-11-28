//! Pure (I/O free) parts of the binaries pipeline:
//! `App\Services\Binaries\HeaderParser`, `PartHandler::validationError()`,
//! `App\Support\SubjectFileCounter` and the regex-backed half of collection naming.
//! Network and database stages build on these.

pub mod collection_name;
pub mod file_counter;
pub mod header;
