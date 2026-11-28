//! TLS for the NNTP connection, built from the `SSL_*` settings.

use std::sync::Arc;

use nntmux_core::config::TlsConfig;
use rustls::crypto::ring;
use rustls::pki_types::CertificateDer;
use rustls::pki_types::pem::PemObject;
use rustls::{ClientConfig, RootCertStore};
use tokio_rustls::TlsConnector;

use crate::error::{NntpError, Result};

/// Build a connector that verifies the server certificate.
///
/// Verification can't be turned off yet: a silent downgrade would behave differently
/// from PHP, so those settings fail loudly until they are ported.
pub fn connector(config: &TlsConfig) -> Result<TlsConnector> {
    if !config.verify_peer || !config.verify_host || config.allow_self_signed {
        return Err(NntpError::Config(
            "SSL_VERIFY_PEER, SSL_VERIFY_HOST and SSL_ALLOW_SELF_SIGNED must keep their defaults (true, true, false) for the Rust client".to_owned(),
        ));
    }
    if config.capath.is_some() {
        return Err(NntpError::Config(
            "SSL_CAPATH is not supported by the Rust client yet; use SSL_CAFILE".to_owned(),
        ));
    }

    let mut roots = RootCertStore::empty();
    match &config.cafile {
        Some(path) => {
            let certificates = CertificateDer::pem_file_iter(path)
                .and_then(|iter| iter.collect::<std::result::Result<Vec<_>, _>>())
                .map_err(|err| NntpError::Tls(format!("cannot read SSL_CAFILE {path}: {err}")))?;
            let (added, _ignored) = roots.add_parsable_certificates(certificates);
            if added == 0 {
                return Err(NntpError::Tls(format!(
                    "SSL_CAFILE {path} holds no usable certificates"
                )));
            }
        }
        None => roots.extend(webpki_roots::TLS_SERVER_ROOTS.iter().cloned()),
    }

    let client = ClientConfig::builder_with_provider(Arc::new(ring::default_provider()))
        .with_safe_default_protocol_versions()
        .map_err(|err| NntpError::Tls(err.to_string()))?
        .with_root_certificates(roots)
        .with_no_client_auth();
    Ok(TlsConnector::from(Arc::new(client)))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn config() -> TlsConfig {
        TlsConfig {
            verify_peer: true,
            verify_host: true,
            allow_self_signed: false,
            cafile: None,
            capath: None,
        }
    }

    #[test]
    fn default_settings_build_a_verifying_connector() {
        assert!(connector(&config()).is_ok());
    }

    #[test]
    fn disabling_verification_is_refused() {
        for mutate in [
            |c: &mut TlsConfig| c.verify_peer = false,
            |c: &mut TlsConfig| c.verify_host = false,
            |c: &mut TlsConfig| c.allow_self_signed = true,
        ] {
            let mut tls = config();
            mutate(&mut tls);
            assert!(matches!(connector(&tls), Err(NntpError::Config(_))));
        }
    }

    #[test]
    fn capath_is_refused_until_ported() {
        let mut tls = config();
        tls.capath = Some("/etc/ssl/certs".to_owned());
        assert!(matches!(connector(&tls), Err(NntpError::Config(_))));
    }

    #[test]
    fn unreadable_cafile_is_a_tls_error() {
        let mut tls = config();
        tls.cafile = Some("/nonexistent/ca.pem".to_owned());
        assert!(matches!(connector(&tls), Err(NntpError::Tls(_))));
    }
}
