<?php

declare( strict_types = 1 );

// phpcs:disable Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase
namespace Miraheze\RequestImport;

/**
 * A class containing constants representing the names of configuration variables,
 * to protect against typos.
 */
class ConfigNames {

	public const string AssignKnownUsers = 'RequestImportAssignKnownUsers';

	public const string ChunkedUploadThreshold = 'RequestImportChunkedUploadThreshold';

	public const string ClaimActor = 'RequestImportClaimActor';

	public const string Directory = 'RequestImportDirectory';

	public const string EnableAutomatedJob = 'RequestImportEnableAutomatedJob';

	public const string EnableChunkedUploads = 'RequestImportEnableChunkedUploads';

	public const string EnableHistoryDetection = 'RequestImportEnableHistoryDetection';

	public const string EnableImageImports = 'RequestImportEnableImageImports';

	public const string EnableRemoteImports = 'RequestImportEnableRemoteImports';

	public const string ExtensionRequirements = 'RequestImportExtensionRequirements';

	public const string ExternalBinaries = 'RequestImportExternalBinaries';

	public const string FileBackend = 'RequestImportFileBackend';

	public const string FileExpiryDays = 'RequestImportFileExpiryDays';

	public const string Groups = 'RequestImportGroups';

	public const string GroupsMode = 'RequestImportGroupsMode';

	public const string HelpUrl = 'RequestImportHelpUrl';

	public const string ImagesChunkSize = 'RequestImportImagesChunkSize';

	public const string ImagesCommand = 'RequestImportImagesCommand';

	public const string InterwikiMap = 'RequestImportInterwikiMap';

	public const string JobTimeLimit = 'RequestImportJobTimeLimit';

	public const string LicenseCompatibility = 'RequestImportLicenseCompatibility';

	public const string MaintenanceCommand = 'RequestImportMaintenanceCommand';

	public const string MaxArchiveEntries = 'RequestImportMaxArchiveEntries';

	public const string MaxExtractedSize = 'RequestImportMaxExtractedSize';

	public const string MaxSkippedImages = 'RequestImportMaxSkippedImages';

	public const string MaxUploadSize = 'RequestImportMaxUploadSize';

	public const string PrivilegedGroups = 'RequestImportPrivilegedGroups';

	public const string RemoteCredentialSecret = 'RequestImportRemoteCredentialSecret';

	public const string RemoteMaxFileSize = 'RequestImportRemoteMaxFileSize';

	public const string RemoteMaxFiles = 'RequestImportRemoteMaxFiles';

	public const string RemoteMaxPages = 'RequestImportRemoteMaxPages';

	public const string RemoteMaxResponseSize = 'RequestImportRemoteMaxResponseSize';

	public const string RemoteMaxRevisions = 'RequestImportRemoteMaxRevisions';

	public const string RemoteOptions = 'RequestImportRemoteOptions';

	public const string RemoteTimeout = 'RequestImportRemoteTimeout';

	public const string RemoteUserAgent = 'RequestImportRemoteUserAgent';

	public const string RequiredRights = 'RequestImportRequiredRights';

	public const string RestrictedRights = 'RequestImportRestrictedRights';

	public const string StalledImportHours = 'RequestImportStalledImportHours';

	public const string TempDirectory = 'RequestImportTempDirectory';

	public const string UsersNotifiedOnAllRequests = 'RequestImportUsersNotifiedOnAllRequests';

	public const string UsersNotifiedOnFailedImports = 'RequestImportUsersNotifiedOnFailedImports';

	public const string XmlCommand = 'RequestImportXmlCommand';
}
