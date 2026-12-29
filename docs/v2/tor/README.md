# Terms of Reference signing

## Current implementation

- Organisation-scoped CP flows prepare Terms of Reference, define signer fields and signature methods, import or invite signers, and set opening and closing times. The public link leads to an access and signing flow; link possession is the current authorization method.
- Acceptance checks the exact invitation token, live flow settings and status, and prevents duplicate or revoked acceptance. The service retains the reviewed terms version and produces a signed PDF with document-hash evidence. The selected signature, including a snapped image, is rendered in the PDF. A completed signer can access the verified copy even when a delivery status is stale.
- Invitation reminders and signed-copy delivery use queues and recovery paths. Failed signing attempts remove newly written local files. TOR recovery is scheduled every five minutes. The deployment must run the default and email queues as well as the scheduler.
- The CP invitation resend path must not reopen completed or revoked invitations. A pending `TorFlowController.php` working-tree change supplies that guard and background queueing; it is not part of the committed release until reviewed and included.

## Acceptance and limits

Focused local tests cover invitation windows, token matching, signature methods, duplicate/revoked access, PDF integrity, reminder and signed-copy recovery, and storage failure. Mail/provider calls are faked in tests. Production workers, remote storage recovery, and real delivery have not been verified by these tests.

Signer identity is not independently verified: the expected name and submitted name are retained separately, but possession of the invitation link authorizes signing and later copy access. Failed remote-photo cleanup and an uncertain provider handoff still need operator reconciliation. Do not describe link possession as identity proof.

Before release, include the reviewed TOR migrations, verify the CP resend guard, run a controlled invitation/sign/download/recovery journey, and confirm that the storage destination can be restored. See [Operations](../operations/README.md) for the release gates. Never run `migrate:fresh`.
