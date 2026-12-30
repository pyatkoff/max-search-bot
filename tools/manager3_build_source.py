"""Recompute the transferable UI identity from two pinned trees. No signing or activation."""
from dataclasses import dataclass, replace
from hashlib import sha256
from typing import Callable
import json
from pathlib import Path
import re
import stat
import tempfile

import manager3_ui_package as ui
from manager3_restore_history import bundled_digests, send
from manager3_ui_snapshot import ExpectedStyles, FirstSwitch

# Read from the trusted installed APP commit, never from the UI transfer.
READ_API = (
    'manager/manager3-read.php', 'manager/manager3-preview.php', 'manager/lib/ManagerHttp.php',
    # The attachment action depends on these readers even when the endpoint is unchanged.
    'integrations/MaxCredentialProvider.php', 'integrations/MaxInboundMediaDownloadAdapter.php',
    'services/DiagnosticLogger.php', 'services/ManagerMediaConversation.php',
    'services/ProjectClientCredentialStore.php', 'services/ProjectClientRegistry.php',
    'services/ProjectMaxConnection.php', 'services/MaxTlsConfig.php',
    'services/ManagerMaxMediaService.php', 'services/ManagerTelegramMediaService.php', 'services/MaxInboundMediaArchiveService.php',
    'services/Manager3ReadAccess.php', 'services/Manager3Perspective.php', 'services/Manager3ReadHttp.php', 'services/Manager3ReadV1.php',
    'services/Manager3ReadPortV1.php', 'services/Manager3ReadServer.php', 'services/Manager3ReadApp.php',
    'services/Manager3ConversationSnapshot.php', 'services/Manager3InboxSnapshot.php',
    'services/Manager3InboxPriority.php', 'services/Manager3TurnSignals.php', 'services/SolAssessment.php',
    'services/Manager3SolSeries.php',
    'services/ManagerReplyQueueService.php', 'services/ManagerDeliveryStateService.php',
    'manager/manager3-deferral.php', 'services/Manager3IdeaDeferral.php',
    'services/Manager3IdeaFeed.php', 'services/Manager3IdeaIndex.php', 'services/Manager3IdeaOrder.php', 'services/Manager3IdeaObligations.php',
    'services/Manager3IdeaSignals.php', 'services/Manager3IdeaValue.php', 'services/Manager3ForecastCalibration.php',
    'services/Manager3DialogueActivity.php',
    'services/Manager3IdeaInterest.php', 'services/ModeledConversionTextSignals.php',
    'services/Manager3TripFit.php', 'services/NightsParser.php', 'services/BudgetParser.php', 'services/DestinationHintService.php',
    'services/AdultsParser.php', 'services/ChildrenParser.php', 'services/ManagerRequestService.php',
    'services/Manager3TripAnswers.php', 'services/ModeledConversionQuestionnaireContext.php',
    'services/Manager3IdeaBookings.php', 'services/Manager3IdeaFollowUps.php', 'services/Manager3IdeaOutreach.php',
    'services/Manager3OfferGap.php', 'services/Manager3SaleReview.php', 'services/Manager3SalesChecks.php',
    'services/Manager3OfferComparison.php', 'services/ManagerSentSelectionPage.php', 'services/ManagerSentSelectionSnapshot.php',
    'services/ManagerSelectionOfferChoice.php', 'services/ManagerSelectionLinks.php', 'services/DateParser.php',
    'services/TravelNames.php', 'resources/travel_names.json',
    'services/ManagerSelectionPackagePrice.php',
    'services/Manager3IdeaReminders.php', 'services/ManagerGhostHandoff.php', 'services/ManagerPreparationPolicy.php',
    'services/ManagerPromiseCalculationService.php', 'services/ManagerRequestProfileService.php',
    'services/TourBookingService.php', 'services/InternalOwnerDialogueScope.php',
    'services/ModeledConversionDealValue.php', 'services/ModeledConversionValueRegistry.php',
    'services/ModeledConversionStream.php', 'services/ModeledConversionSemanticPrediction.php',
    # Include shared access, routing and conversation readers in both switch
    # and rollback evidence. Their bytes come from the installed APP only.
    'services/ManagerRequestContext.php', 'services/ManagerAuthService.php',
    'services/ManagerConversationAccessPolicy.php', 'services/ManagerSupervisorAccessService.php',
    'services/RoutingAccessService.php', 'services/RegionalRoutingScopeService.php',
    'services/ManagerAvailabilityService.php', 'services/RegionalTerritoryCatalog.php',
    'services/ConversationEntryRegionService.php', 'services/ProjectConfiguration.php',
    'services/ProjectAccessService.php', 'services/ProjectConfig.php',
    'services/ConversationDb.php', 'services/ConversationRecordClock.php',
    'services/ManagerConversationService.php', 'services/ManagerCustomerAvatarService.php',
    'services/ManagerCallbackPresentationService.php', 'services/ManagerAiDraftContextService.php',
    'services/ManagerAutomaticDraftService.php', 'services/ManagerPreparationEligibility.php',
    'services/ManagerPreparedReplyService.php',
)

REVIEW_ONLY = ('manager3/README.md', 'tests/visual/manager3-shell.spec.js')


def _changed(repo, base, head, allowed):
    # Compare complete trees. A path filter here would silently drop a server change.
    result = ui.git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none',
                    '--no-renames', '--name-status', '-z', base, head, '--')
    entries = result.removesuffix(b'\0').split(b'\0')
    files = {path.decode('utf-8') for path in entries[1::2]}
    if (not result.endswith(b'\0') or entries[::2] != [b'M'] * len(files)
            or not files <= set(allowed)):
        raise ValueError('unverified Manager3 scope')
    ui.read_blobs(repo, base, (), mode_only=files)
    ui.read_blobs(repo, head, (), mode_only=files)
    return files


def _digest(binding):
    wire = json.dumps(binding, ensure_ascii=False, sort_keys=True, separators=(',', ':')) + '\n'
    return sha256(wire.encode()).hexdigest()


def observe_source(repo: Path, base: str, reviewed: str, source: str):
    """The observer owns all three pins. Never accept a sender's list of changed files."""
    for ref in (base, reviewed, source):
        if not re.fullmatch('[a-f0-9]{40}', ref) or ui.git(repo, 'cat-file', '-t', ref) != b'commit\n':
            raise ValueError('invalid revision')
    ui.git(repo, 'merge-base', '--is-ancestor', base, reviewed)
    reviewed_files = _changed(repo, base, reviewed, (*ui.RELEASE_CHANGES, *REVIEW_ONLY))
    changed = _changed(repo, base, source, ui.RELEASE_CHANGES)
    if changed != reviewed_files.difference(REVIEW_ONLY):
        raise ValueError('incomplete Manager3 source')
    # Identical labels or a matching manifest cannot stand in for Git blob equality.
    if ui.read_blobs(repo, reviewed, changed) != ui.read_blobs(repo, source, changed):
        raise ValueError('different Manager3 source')
    with tempfile.TemporaryDirectory() as work:
        output = Path(work) / 'build'
        packet = send(repo, base, source, output)
        receipt = ui.verify(repo, base, source, output, interface=True)
        manifest = json.loads((output / receipt['version'] / 'manifest.json').read_bytes())
    css = bool(changed.intersection(ui.STYLES.values()))
    js = bool(changed.difference(ui.STYLES.values(), (ui.READ_PROFILE,)))
    kind = '+'.join(name for name, present in (
        ('css', css), ('js', js), ('read', ui.READ_PROFILE in changed)) if present)
    # The receiver independently recomputes this exact wire format using
    # deployment_release.digest and the bytes it actually recovered.
    binding = dict(schema='anytour.manager3-reviewed-ui.v1', reviewed=reviewed, **receipt,
                   assets=manifest['assets'], bundled=bundled_digests(repo, base),
                   transfer_sha256=sha256(packet).hexdigest())
    return dict(phase='source_observation_only', **binding,
                kind=kind,
                **({'read_manifest': json.dumps(manifest, separators=(',', ':'))} if 'read' in manifest else {}),
                changed=sorted(changed), review_only=sorted(reviewed_files - changed),
                review_sha256=_digest(binding),
                manager3_admitted=False, perform_actions=False)


def _check_installation(record, digest, base):
    # Scope only. The digest must come from the publisher's authenticated
    # resolveCurrent/readRecord, never from the UI sender or this function.
    stages = ('provenance', 'key', 'bundle', 'sync', 'migration', 'max_webhook',
              'metrika_cron', 'install_checks', 'smoke', 'diagnostics')
    if not isinstance(record, dict) or _digest(record) != digest:
        raise ValueError('changed Manager3 installation receipt')
    release = record.get('repository_release')
    if (record.get('schema') != 2 or record.get('sha') != base or record.get('install_attempt') != 1
            or any(record.get(stage) != 'success' for stage in stages)
            or not isinstance(release, dict) or release.get('kind') != 'installed'
            or release.get('phase') != 'pending_terminal' or release.get('repository_sha') != base
            or release.get('application_sha') != base or not isinstance(release.get('release'), dict)
            or not isinstance(record.get('run_id'), str) or not re.fullmatch('[1-9][0-9]*', record['run_id'])
            or release['release'].get('run_id') != record['run_id']):
        raise ValueError('unexpected Manager3 installation receipt')


def _checkout(app, installed):
    # No Git process under the lock. A normal checkout with detached HEAD or a
    # loose local branch is sufficient. Unknown layouts must not fall back to
    # the package SHA or to an earlier reading.
    def read(path):
        info = path.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or path.resolve(strict=True) != path:
            raise ValueError('invalid Manager3 checkout')
        with path.open('rb') as f:
            return f.read(512)

    git = app / '.git'
    head = read(git / 'HEAD')
    branch = re.fullmatch(rb'ref: (refs/heads/[a-zA-Z0-9_./-]{1,240})\n', head)
    if branch:
        name = branch[1].decode()
        if any(part in ('', '.', '..') for part in name.split('/')):
            raise ValueError('invalid Manager3 checkout')
        head = read(git / name)
    if head != installed.encode() + b'\n':
        raise ValueError('changed Manager3 checkout')


@dataclass(frozen=True)
class ReceivedObservation:
    files: FirstSwitch
    record_digest: str
    review_digest: str
    merge: str

    @property
    def state(self):
        return self.files.state


@dataclass(frozen=True)
class ReceivedSwitch:
    expected: ExpectedStyles
    record_digest: str
    review_digest: str
    merge: str
    read_record: Callable[[], dict]

    def _current(self, app):
        _check_installation(self.read_record(), self.record_digest, self.expected.installed)
        _checkout(app, self.expected.installed)

    def first_switch(self, app, fd):
        self._current(app)
        state = self.expected.first_switch(app, fd)
        self._current(app)
        return ReceivedObservation(state, self.record_digest, self.review_digest, self.merge)

    def recheck_first_switch(self, app, fd, observed):
        if self.first_switch(app, fd) != observed:
            raise ValueError('stale Manager3 first switch')


def prepare_received_switch(repo, pin, *, installed_repo, installed, record_digest, read_record):
    """After withReviewedBuild, outside the lock, on its reconstructed repository.

    The caller supplies the independently verified review pins and installed APP
    revision. read_record must reread the publisher's local installation evidence
    without network I/O. This snapshot grants no approval or switch authority.
    """
    base, source, merge, reviewed = (pin.get(k) for k in ('base', 'source', 'merge', 'reviewed'))
    if installed != base or not all(isinstance(v, str) and re.fullmatch('[a-f0-9]{40}', v)
                                    for v in (base, source, merge, reviewed)):
        raise ValueError('unexpected installed Manager3 base')
    _check_installation(read_record(), record_digest, installed)
    transfer = pin.get('transfer_sha256')
    if not isinstance(transfer, str) or not re.fullmatch('[a-f0-9]{64}', transfer):
        raise ValueError('missing Manager3 transfer')
    tree = ui.git(repo, 'rev-parse', source + '^{tree}').decode().strip()
    actual = ui.git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().strip()
    if actual != ' '.join((base, source, tree)):
        raise ValueError('unexpected Manager3 merge')
    version = pin.get('version')
    snapshot = ExpectedStyles.prepare(repo, installed, active=(base, source, version), interface=True)
    # Prepare exact API bytes once, before entering the publisher's lock.
    # Both the bundled and active paths already recheck core bytes and identity.
    api = ui.read_blobs(installed_repo, installed, READ_API)
    profile = ui.read_profile_base(installed_repo, installed)
    snapshot = replace(snapshot, core=(*snapshot.core, *api.items(), *profile.items()))
    files = dict(snapshot.files)
    binding = dict(schema='anytour.manager3-reviewed-ui.v1', reviewed=reviewed, base=base,
                   source=source, version=version, transfer_sha256=transfer,
                   assets={name: sha256(files[name]).hexdigest() for name in ui.INTERFACE},
                   bundled=bundled_digests(repo, base))
    if _digest(binding) != pin.get('review_sha256'):
        raise ValueError('different Manager3 review')
    return ReceivedSwitch(snapshot, record_digest, pin['review_sha256'], merge, read_record)
