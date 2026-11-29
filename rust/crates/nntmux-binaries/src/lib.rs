//! Pure (I/O free) parts of the binaries pipeline:
//! `App\Services\Binaries\HeaderParser`, `PartHandler::validationError()`,
//! `App\Support\SubjectFileCounter`. Network and database stages build on these.

pub mod blacklist;
pub mod cleaning;
pub mod db;
pub mod file_counter;
pub mod header;
pub mod ownership;
pub mod pipeline;
pub mod ranges;
pub mod schedule;
pub mod xref;
