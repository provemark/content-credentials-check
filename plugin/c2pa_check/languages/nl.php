<?php

// Every string the plugin shows, in Dutch (SPEC-008). Keys as in en.php;
// "Content Credentials" stays in English, "resource" is "bron" as in
// ResourceSpace's own Dutch.

$lang['c2pa_check_title'] = 'Content Credentials-controle';
$lang['c2pa_check_environment'] = 'Omgeving';
$lang['c2pa_check_intro'] = 'De plugin werkt alleen als aan alle eisen hieronder is voldaan. '
    . 'Hij wijzigt nooit een bron of een bestand.';
$lang['c2pa_check_operational'] = 'De plugin werkt.';
$lang['c2pa_check_not_operational'] = 'De plugin werkt niet: '
    . 'hij doet niets totdat aan alle eisen hieronder is voldaan.';

$lang['c2pa_check_column_requirement'] = 'Eis';
$lang['c2pa_check_column_result'] = 'Resultaat';
$lang['c2pa_check_column_found'] = 'Gevonden';

$lang['c2pa_check_check_php'] = 'PHP 8.3 of nieuwer';
$lang['c2pa_check_check_openssl'] = 'PHP-extensie openssl';
$lang['c2pa_check_check_mbstring'] = 'PHP-extensie mbstring';
$lang['c2pa_check_check_verifier'] = 'Meegeleverde verifier (provemark/c2pa-verifier)';
$lang['c2pa_check_check_exiftool'] = 'ExifTool';
$lang['c2pa_check_check_tables'] = 'Databasetabellen';

$lang['c2pa_check_reason_ok'] = 'OK';
$lang['c2pa_check_reason_too_old'] = 'Te oud';
$lang['c2pa_check_reason_missing'] = 'Ontbreekt';
$lang['c2pa_check_reason_mismatch'] = 'Versie komt niet overeen met de versie die Composer installeerde';
$lang['c2pa_check_reason_elsewhere'] = 'Geladen van buiten de plugin';
$lang['c2pa_check_reason_not_loadable'] = 'Kon niet worden geladen';
$lang['c2pa_check_reason_not_attempted'] = 'Niet geprobeerd';
$lang['c2pa_check_reason_not_found'] = 'Niet gevonden';
$lang['c2pa_check_reason_not_working'] = 'Werkt niet';
$lang['c2pa_check_reason_tables_incomplete'] = 'Een tabel of kolom ontbreekt en kon niet worden toegevoegd';

// SPEC-004: panel on the resource page.
$lang['c2pa_check_panel_title'] = 'Content Credentials';
$lang['c2pa_check_status_trusted'] = 'Content Credentials geverifieerd; de ondertekenaar staat op een '
    . 'vertrouwenslijst.';
$lang['c2pa_check_status_valid'] = 'Content Credentials intact: het bestand is niet gewijzigd sinds het werd '
    . 'ondertekend. De ondertekenaar is niet gecontroleerd aan de hand van een vertrouwenslijst.';
$lang['c2pa_check_status_invalid'] = 'Content Credentials aanwezig, maar ze kloppen niet: '
    . 'het bestand of de Content Credentials zijn na het ondertekenen gewijzigd, of beschadigd.';
// SPEC-013
$lang['c2pa_check_status_expired'] = 'Content Credentials aanwezig: het bestand is niet gewijzigd sinds het werd '
    . 'ondertekend, maar het certificaat van de ondertekenaar is verlopen.';
$lang['c2pa_check_timestamp_untrusted'] = 'Het bestand draagt een tijdstempel van %s (UTC) dat laat zien wanneer '
    . 'het werd ondertekend. De tijdstempeldienst staat niet op een vertrouwenslijst, dus de plugin kan niet '
    . 'bevestigen dat het certificaat toen geldig was.';
$lang['c2pa_check_timestamp_untrusted_undated'] = 'Het bestand draagt een tijdstempel dat laat zien wanneer het '
    . 'werd ondertekend. De tijdstempeldienst staat niet op een vertrouwenslijst, dus de plugin kan niet '
    . 'bevestigen dat het certificaat toen geldig was.';
$lang['c2pa_check_timestamp_none'] = 'Het bestand draagt geen tijdstempel, dus wanneer het werd ondertekend kan '
    . 'niet worden bevestigd.';
$lang['c2pa_check_status_none'] = 'Dit bestand heeft geen Content Credentials.';
$lang['c2pa_check_status_unsupported'] = 'Dit bestandsformaat wordt niet op Content Credentials gecontroleerd.';
$lang['c2pa_check_status_error'] = 'De Content Credentials konden niet worden gecontroleerd.';
$lang['c2pa_check_status_not_checked'] = 'Niet gecontroleerd. Het bestand is geüpload voordat de plugin actief was.';

$lang['c2pa_check_panel_checked'] = 'Gecontroleerd';
$lang['c2pa_check_panel_verifier'] = 'Verifier';
$lang['c2pa_check_panel_format'] = 'Formaat';
$lang['c2pa_check_panel_sha256'] = 'SHA-256 van het gecontroleerde bestand';
$lang['c2pa_check_panel_reason'] = 'Reden';

// Failure codes (C2PA 2.4 section 15) with a sentence.
$lang['c2pa_check_code_assertion.dataHash.mismatch'] = 'De inhoud van het bestand is na het ondertekenen gewijzigd.';
$lang['c2pa_check_code_assertion.hashedURI.mismatch'] = 'Een deel van de Content Credentials is na het ondertekenen '
    . 'gewijzigd.';
$lang['c2pa_check_code_claimSignature.mismatch'] = 'De handtekening past niet bij wat werd ondertekend.';
$lang['c2pa_check_code_signingCredential.untrusted'] = 'De ondertekenaar staat niet op een vertrouwenslijst.';
$lang['c2pa_check_code_signingCredential.expired'] = 'Het certificaat van de ondertekenaar is niet geldig op het '
    . 'moment van controleren: de datum van vandaag, tenzij een vertrouwd tijdstempel laat zien wanneer het '
    . 'bestand werd ondertekend.';
$lang['c2pa_check_code_general.error'] = 'De verifier kon het bestand niet lezen.';

// SPEC-003: personal data, in the panel for administrators.
$lang['c2pa_check_privacy_title'] = 'Persoonsgegevens';
$lang['c2pa_check_privacy_reader_note'] = 'Alleen zichtbaar voor wie er het recht toe heeft. Soorten gegevens '
    . 'en waar ze staan; geen waarden.';
$lang['c2pa_check_privacy_none'] = 'Geen persoonsgegevens gevonden op de gecontroleerde plaatsen.';
$lang['c2pa_check_privacy_error'] = 'Het bestand kon niet op persoonsgegevens worden gecontroleerd.';
$lang['c2pa_check_category_location'] = 'GPS-locatie';
$lang['c2pa_check_category_place'] = 'Plaatsnaam, adres of coördinaten'; // SPEC-017
$lang['c2pa_check_category_device_serial'] = 'Serienummer van camera of lens';
$lang['c2pa_check_category_person_name'] = 'Naam van een persoon';
$lang['c2pa_check_category_depicted_person'] = 'Naam van een persoon op de foto'; // SPEC-017
$lang['c2pa_check_category_contact'] = 'Contactgegevens';
$lang['c2pa_check_category_rights'] = 'Rechthebbende of naamsvermelding (vaak een persoonsnaam)';
$lang['c2pa_check_category_maker_note'] = 'Gegevens van de cameramaker (kan serienummers of namen bevatten)';
$lang['c2pa_check_category_embedded_image'] =
    'Ingesloten afbeelding (kan de foto tonen van vóór bijsnijden of bewerken)';
$lang['c2pa_check_category_file_name'] = 'Naam van een eerder bestand (kan een persoonsnaam bevatten)';
$lang['c2pa_check_category_identity'] = 'Identiteitsverklaring';
$lang['c2pa_check_where_file'] = 'in de metadata van het bestand';
$lang['c2pa_check_where_manifest'] = 'in de Content Credentials';
$lang['c2pa_check_where_ingredient_manifest'] = 'in de Content Credentials van een onderdeel';
$lang['c2pa_check_privacy_warning'] = 'Metadata verwijderen bij downloaden haalt dit niet weg: '
    . 'het maakt deel uit van de Content Credentials, en het daar verwijderen maakt ze ongeldig.';

// SPEC-005: downloads, on the setup page.
$lang['c2pa_check_downloads_title'] = 'Downloads en Content Credentials';
$lang['c2pa_check_downloads_unchanged'] = 'Met deze instellingen laten downloads van originelen de bestanden '
    . 'ongewijzigd, dus hun Content Credentials blijven intact.';
$lang['c2pa_check_downloads_can_break'] = 'Met deze instellingen kunnen downloads van originelen de Content '
    . 'Credentials ongeldig maken:';
$lang['c2pa_check_downloads_unknown'] = 'De downloadinstellingen konden niet worden gecontroleerd.';
$lang['c2pa_check_downloads_cause_strip'] = 'Downloads verwijderen bestaande metadata. Dat maakt de Content '
    . 'Credentials ongeldig en laat de persoonsgegevens in het manifest staan. Zet $exiftool_remove_existing uit '
    . 'om de Content Credentials intact te houden.';
$lang['c2pa_check_downloads_cause_write_optional'] = 'Gebruikers kunnen kiezen om bij downloaden metadata te '
    . 'schrijven, en sommige gekoppelde velden zijn schrijfbaar. Maak die velden alleen-lezen, of zet '
    . '$force_exiftool_write_metadata = true met $exiftool_write_option = false.';
$lang['c2pa_check_downloads_cause_write_forced'] = 'Elke download schrijft metadata, en sommige gekoppelde velden '
    . 'zijn schrijfbaar. Maak die velden alleen-lezen, of zet $exiftool_write_option = false.';
$lang['c2pa_check_downloads_no_process'] = 'In bestanden waarvan de extensie in $exiftool_no_process staat, wordt '
    . 'geen metadata geschreven. Voorbeeldweergaven bevatten nooit Content Credentials.';

// SPEC-005: map position, in the panel for administrators.
$lang['c2pa_check_map_warning'] = 'De GPS-locatie in dit bestand is overgenomen als kaartpositie van de bron, '
    . 'die iedereen ziet die deze bron kan bekijken. Metadata verwijderen bij downloaden haalt die niet weg. '
    . 'Wis de kaartpositie van deze bron, of zet $disable_geocoding voor de hele installatie.';

// SPEC-006: scan of the existing library and the report.
$lang['c2pa_check_scan_title'] = 'Bestaande bronnen';
$lang['c2pa_check_scan_not_checked'] = '%n bronnen zijn nog niet gecontroleerd.';
$lang['c2pa_check_scan_not_checked_one'] = '1 bron is nog niet gecontroleerd.';
$lang['c2pa_check_scan_all_checked'] = 'Alle bronnen zijn gecontroleerd.';
$lang['c2pa_check_scan_unknown'] = 'Het aantal nog niet gecontroleerde bronnen kon niet worden gelezen.';
$lang['c2pa_check_scan_cron'] = 'Bronnen die er al waren voor de plugin, worden gecontroleerd wanneer de cron-taak '
    . 'van ResourceSpace draait; als dit aantal niet daalt, draait de cron-taak niet:';
$lang['c2pa_check_scan_report_link'] = 'Open het rapport';
$lang['c2pa_check_report_title'] = 'Content Credentials-rapport';
$lang['c2pa_check_report_scope_unreadable'] = 'Het aantal bronnen kon niet worden gelezen.';
$lang['c2pa_check_report_rows_unreadable'] = 'De opgeslagen resultaten konden niet worden gelezen; het rapport '
    . 'hieronder is leeg.';
$lang['c2pa_check_report_in_scope'] = 'Bronnen';
$lang['c2pa_check_report_checked'] = 'Gecontroleerd';
$lang['c2pa_check_report_not_checked'] = 'Nog niet gecontroleerd';
$lang['c2pa_check_report_without_file'] = 'Zonder bestand';
$lang['c2pa_check_report_verdicts'] = 'Content Credentials';
$lang['c2pa_check_report_verdict_trusted'] = 'Geverifieerd, ondertekenaar op een vertrouwenslijst';
$lang['c2pa_check_report_verdict_valid'] = 'Intact';
$lang['c2pa_check_report_verdict_invalid'] = 'Kloppen niet';
$lang['c2pa_check_report_verdict_expired'] = 'Certificaat verlopen';
$lang['c2pa_check_report_verdict_none'] = 'Geen';
$lang['c2pa_check_report_verdict_unsupported'] = 'Formaat niet gecontroleerd';
$lang['c2pa_check_report_verdict_error'] = 'Kon niet worden gecontroleerd';
$lang['c2pa_check_report_personal_data'] = 'Persoonsgegevens (bronnen)';
$lang['c2pa_check_report_in_file'] = 'In de metadata van het bestand';
$lang['c2pa_check_report_in_credentials'] = 'In de Content Credentials';
$lang['c2pa_check_report_map'] = 'GPS-locatie overgenomen als kaartpositie';
$lang['c2pa_check_report_list_title'] = 'Bronnen die aandacht vragen';
$lang['c2pa_check_report_shown'] = '%shown van %total getoond.';
$lang['c2pa_check_report_csv'] = 'Download de volledige lijst als CSV';
$lang['c2pa_check_report_nothing'] = 'Geen enkele bron vraagt aandacht.';
$lang['c2pa_check_report_col_resource'] = 'Bron';
$lang['c2pa_check_report_col_verdict'] = 'Content Credentials';
$lang['c2pa_check_report_col_map'] = 'Kaartpositie overgenomen';
$lang['c2pa_check_report_col_checked_at'] = 'Gecontroleerd op';
$lang['c2pa_check_report_yes'] = 'ja';
$lang['c2pa_check_report_no'] = 'nee';

// SPEC-005 AC9: the short line on the resource page.
$lang['c2pa_check_download_line'] = 'Downloads van het origineel kunnen deze Content Credentials ongeldig maken; '
    . 'zie de instellingenpagina van de plugin.';
$lang['c2pa_check_download_line_unknown'] = 'Of downloads van het origineel deze Content Credentials ongeldig kunnen '
    . 'maken, kon niet worden bepaald; zie de instellingenpagina van de plugin.';
$lang['c2pa_check_download_line_link'] = 'Open de instellingenpagina';

// SPEC-007: ExifTool did not answer within the time limit.
$lang['c2pa_check_reason_timed_out'] = 'Antwoordde niet op tijd';

// SPEC-009: resources checked with another verifier version.
$lang['c2pa_check_scan_outdated'] = '%n bronnen zijn gecontroleerd met een andere versie van de verifier; '
    . 'de cron-taak controleert ze opnieuw.';
$lang['c2pa_check_scan_outdated_unknown'] = 'Het aantal bronnen dat met een andere versie van de verifier is '
    . 'gecontroleerd, kon niet worden gelezen.';

// SPEC-011: resources read with another ExifTool version.
$lang['c2pa_check_scan_exiftool_outdated'] = 'De metadata van %n bronnen is gelezen met een andere versie van '
    . 'ExifTool; de cron-taak leest die opnieuw.';
$lang['c2pa_check_scan_exiftool_outdated_unknown'] = 'Het aantal bronnen dat met een andere versie van ExifTool is '
    . 'gelezen, kon niet worden gelezen.';

// SPEC-016: the signer, for administrators.
$lang['c2pa_check_panel_signer'] = 'Ondertekend door (volgens het certificaat)';
$lang['c2pa_check_panel_signer_note'] = 'Deze naam is niet bevestigd. Het kan de naam van een persoon zijn.';
$lang['c2pa_check_panel_signer_trusted'] = 'Een certificaatuitgever op uw vertrouwenslijst staat in voor deze naam. '
    . 'Het kan de naam van een persoon zijn.';

// SPEC-019: levels and advice, for administrators. Wording as approved.
$lang['c2pa_check_level_high'] = 'Hoog';
$lang['c2pa_check_level_medium'] = 'Middel';
$lang['c2pa_check_level_low'] = 'Laag';
$lang['c2pa_check_level_note'] = 'Het niveau geeft aan wat u het eerst moet bekijken. Het is geen juridisch oordeel.';
$lang['c2pa_check_removing_breaks'] = 'Dit bestand heeft Content Credentials. Persoonsgegevens '
    . 'eruit verwijderen maakt die ongeldig.';
$lang['c2pa_check_advice_location'] = 'Controleer of deze plek openbaar mag zijn; het kan '
    . 'bijvoorbeeld een woonadres zijn.';
$lang['c2pa_check_advice_place'] = 'Controleer of deze plaats of dit adres openbaar mag zijn.';
$lang['c2pa_check_advice_device_serial'] = 'Hiermee zijn foto\'s aan één camera te koppelen, en zo aan de maker.';
$lang['c2pa_check_advice_person_name'] = 'Controleer of deze persoon genoemd mag worden.';
$lang['c2pa_check_advice_depicted_person'] = 'Controleer of de persoon op de foto genoemd mag worden.';
$lang['c2pa_check_advice_contact'] = 'Controleer of deze contactgegevens voor het publiek bedoeld zijn.';
$lang['c2pa_check_advice_rights'] = 'Meestal bedoeld om te tonen. Controleer of er een privépersoon in staat.';
$lang['c2pa_check_advice_maker_note'] = 'De plugin kan dit niet volledig lezen. Bekijk het bestand '
    . 'met een metadataprogramma.';
$lang['c2pa_check_advice_embedded_image'] = 'Vergelijk deze met de foto: er kan op staan wat is weggesneden.';
$lang['c2pa_check_advice_file_name'] = 'Controleer of de naam een persoon of onderwerp verraadt.';
$lang['c2pa_check_advice_identity'] = 'Controleer of de ondertekenaar met naam bekend mag zijn.';
$lang['c2pa_check_report_col_level'] = 'Niveau';
$lang['c2pa_check_report_levels'] = 'Niveaus (bronnen)';
$lang['c2pa_check_report_all'] = 'Alles';
$lang['c2pa_check_report_nothing_level'] = 'Geen enkele bron heeft dit niveau.';

// SPEC-019: the choice of the profile, on the setup page. Wording as approved.
$lang['c2pa_check_profile'] = 'Profiel';
$lang['c2pa_check_profile_general'] = 'Algemeen';
$lang['c2pa_check_profile_source'] = 'Bronbescherming';

// SPEC-020: the report of one collection. Wording as approved.
$lang['c2pa_check_collection'] = 'Collectie';
$lang['c2pa_check_collection_library'] = 'Rapport van de hele bibliotheek';
$lang['c2pa_check_collection_unavailable'] = 'Deze collectie bestaat niet, of u mag deze niet openen.';
$lang['c2pa_check_collection_not_checked_one'] = '1 bron in deze collectie is nog niet gecontroleerd. Dit '
    . 'rapport zegt daar niets over.';
$lang['c2pa_check_collection_not_checked'] = '%n bronnen in deze collectie zijn nog niet gecontroleerd. '
    . 'Dit rapport zegt daar niets over.';
$lang['c2pa_check_collection_empty'] = 'Deze collectie bevat zelf geen bronnen.';

// SPEC-021: data after the end of the image. Wording as approved.
$lang['c2pa_check_category_after_image'] = 'Gegevens achter de afbeelding (kan een filmpje of ander bestand zijn)';
$lang['c2pa_check_advice_after_image'] = 'Controleer wat dit is; op de afbeelding is het niet te zien.';
$lang['c2pa_check_where_in_file'] = 'in het bestand'; // amendment 1

// SPEC-022: a resource marked as reviewed. Wording as approved.
$lang['c2pa_check_review_mark'] = 'Markeer als beoordeeld';
$lang['c2pa_check_review_done'] = 'Beoordeeld door %u op %d.';
$lang['c2pa_check_review_done_many'] = 'Beoordeeld door %u op %d, samen met %n andere.';
$lang['c2pa_check_review_done_one'] = 'Beoordeeld door %u op %d, samen met 1 andere.';
$lang['c2pa_check_review_remove'] = 'Markering weghalen';
$lang['c2pa_check_review_again'] = 'Eerder beoordeeld, maar er is sindsdien iets nieuws gevonden. Opnieuw beoordelen.';
$lang['c2pa_check_review_changed'] = 'Deze bron is gewijzigd sinds u de pagina opende. Bekijk de bron opnieuw.';
$lang['c2pa_check_review_former_user'] = 'een voormalige gebruiker';
$lang['c2pa_check_review_open'] = 'Te beoordelen';
$lang['c2pa_check_review_reviewed'] = 'Beoordeeld';
$lang['c2pa_check_review_all'] = 'Alles';
$lang['c2pa_check_review_unknown'] = 'Niet te lezen welke bronnen zijn beoordeeld. Ze worden allemaal getoond.';

// SPEC-023: the values of one resource. Wording as approved.
$lang['c2pa_check_values_present'] = 'Aanwezig; wordt hier niet getoond.';
$lang['c2pa_check_values_more'] = 'Er zijn er meer; de eerste 100 worden getoond.';
$lang['c2pa_check_values_button'] = 'Waarden bekijken';
$lang['c2pa_check_values_title'] = 'Persoonsgegevens in dit bestand';
$lang['c2pa_check_values_note'] = 'Zojuist uit het bestand gelezen. Niets op deze pagina wordt bewaard.';
$lang['c2pa_check_values_changed'] = 'Het bestand is gewijzigd sinds de laatste controle.';
$lang['c2pa_check_values_incomplete'] = 'Niet alle waarden konden worden gelezen.';
$lang['c2pa_check_values_none'] = 'In dit bestand zijn geen persoonsgegevens gevonden.';
$lang['c2pa_check_values_back'] = 'Terug naar de bron';

// SPEC-024: searches in ResourceSpace. Wording as approved.
$lang['c2pa_check_search_link'] = 'Tonen in ResourceSpace';
$lang['c2pa_check_search_note'] = 'Gearchiveerde bronnen, en andere die een gewone zoekopdracht overslaat, '
    . 'worden niet getoond.';
$lang['c2pa_check_search_personal'] = 'Persoonsgegevens: %s';
$lang['c2pa_check_search_credentials'] = 'Content Credentials: %s';

// SPEC-025: unchanged downloads, on the setup page. Wording as approved.
$lang['c2pa_check_unchanged'] = 'Bestanden met Content Credentials ongewijzigd downloaden';
$lang['c2pa_check_unchanged_on'] = 'Bestanden met geldige Content Credentials worden ongewijzigd gedownload. '
    . 'ResourceSpace schrijft of verwijdert er geen metadata in.';
$lang['c2pa_check_unchanged_note'] = 'Let op: ResourceSpace is ingesteld om bij downloaden metadata te verwijderen. '
    . 'Met deze optie aan gebeurt dat bij deze bestanden niet: persoonsgegevens, zoals een GPS-locatie, '
    . 'blijven er dan in staan.';

// SPEC-026: warning about or blocking downloads. Wording as approved.
$lang['c2pa_check_guard'] = 'Downloads van niet-beoordeelde bestanden met persoonsgegevens van niveau Hoog';
$lang['c2pa_check_guard_off'] = 'Uit';
$lang['c2pa_check_guard_warn'] = 'Waarschuwen';
$lang['c2pa_check_guard_block'] = 'Blokkeren';
$lang['c2pa_check_guard_clean'] = 'Opschonen'; // SPEC-027 AC1
$lang['c2pa_check_guard_user'] = 'Dit bestand kan persoonsgegevens bevatten. Kijk wat erin staat voordat u het deelt.';
$lang['c2pa_check_guard_admin'] = 'Dit bestand bevat persoonsgegevens van niveau Hoog en is nog niet beoordeeld.';
$lang['c2pa_check_guard_not_checked'] = 'Dit bestand is nog niet op persoonsgegevens gecontroleerd.';
$lang['c2pa_check_guard_blocked'] = 'Dit bestand kan pas worden gedownload als het is beoordeeld.';
// SPEC-027 AC7: the resource page and the setup page.
$lang['c2pa_check_guard_copy'] = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata en '
    . 'zonder Content Credentials.';
$lang['c2pa_check_guard_clean_does'] = 'Met Opschonen worden JPEG-, PNG-, WebP- en TIFF-bestanden van één pagina '
    . 'gedownload als kopie zonder metadata en zonder Content Credentials; andere bestanden worden geblokkeerd, '
    . 'net als een bestand waarvan de kopie de controle van de plugin niet doorstaat. Persoonsgegevens in de '
    . 'afbeelding zelf blijven staan.';
// SPEC-026 amendment 1: the page of a collection's download.
$lang['c2pa_check_guard_left_out'] = 'Bestanden die worden weggelaten tot ze zijn beoordeeld: %n.';
// SPEC-027 AC5: the page of a collection's download.
$lang['c2pa_check_guard_cleaned'] = 'Bestanden die worden gedownload als kopie zonder persoonsgegevens '
    . 'in de metadata: %n.';
// SPEC-026 AC9: the setup page.
$lang['c2pa_check_guard_gaps'] = 'Deze wegen naar een bestand worden niet tegengehouden: het adres van het bestand in '
    . 'de filestore, de API als $hide_real_filepath uit staat, alternatieve bestanden in een collectie, IIIF en '
    . 'andere plugins. Alleen de webserver kan de eerste afsluiten.';
$lang['c2pa_check_downloads_unchanged_first'] = 'Bestanden met geldige Content Credentials worden ongewijzigd '
    . 'gedownload (zie hieronder). Wat volgt geldt voor de andere bestanden.';

// SPEC-028: earlier signers and action texts. Wording as approved.
$lang['c2pa_check_category_earlier_signer'] = 'Naam van een eerdere ondertekenaar (kan een persoon zijn)';
$lang['c2pa_check_advice_earlier_signer'] = 'Controleer of deze naam doorgegeven mag worden.';
$lang['c2pa_check_category_action_text'] = 'Tekst bij een vastgelegde bewerking (kan een naam bevatten)';
$lang['c2pa_check_advice_action_text'] = 'Bekijk de tekst via Waarden bekijken.';

// SPEC-029: the setup page's section on signing (AC2).
$lang['c2pa_check_signing_title'] = 'Opgeschoonde kopieën ondertekenen';
$lang['c2pa_check_signing_ok'] = 'Ondertekenen werkt.';
$lang['c2pa_check_signing_not_working'] = 'Ondertekenen werkt niet:';
$lang['c2pa_check_signing_version'] = 'c2patool';
$lang['c2pa_check_signing_organization'] = 'Organisatie in het certificaat';
$lang['c2pa_check_signing_name'] = 'Naam in het certificaat';
$lang['c2pa_check_signing_until'] = 'Certificaat geldig tot';
$lang['c2pa_check_signing_note'] = 'Iedereen die een ondertekende kopie ontvangt, ziet deze organisatie en naam.';
$lang['c2pa_check_signing_reason_not_configured'] = 'Ondertekenen is niet ingesteld. De serverbeheerder '
    . 'kan het instellen '
    . 'in het configuratiebestand van ResourceSpace.';
$lang['c2pa_check_signing_reason_incomplete'] = 'niet alle drie de paden staan in het configuratiebestand (c2patool, '
    . 'certificaatketen, sleutel).';
$lang['c2pa_check_signing_reason_tool_not_working'] = 'c2patool is niet gevonden of werkt niet.';
$lang['c2pa_check_signing_reason_tool_timed_out'] = 'c2patool antwoordde niet op tijd.';
$lang['c2pa_check_signing_reason_tool_too_old'] = 'c2patool is ouder dan versie 0.29.0.';
$lang['c2pa_check_signing_reason_chain_unreadable'] = 'de certificaatketen is niet te lezen.';
$lang['c2pa_check_signing_reason_certificate_expired'] = 'het certificaat is verlopen.';
$lang['c2pa_check_signing_reason_certificate_not_yet_valid'] = 'het certificaat is nog niet geldig.';
$lang['c2pa_check_signing_reason_certificate_purpose'] = 'het certificaat is niet bedoeld voor het '
    . 'ondertekenen van Content '
    . 'Credentials.';
$lang['c2pa_check_signing_reason_key_in_web_folder'] = 'de sleutel staat in de webmap van ResourceSpace.';
$lang['c2pa_check_signing_reason_key_unreadable'] = 'ResourceSpace kan de sleutel niet lezen.';
$lang['c2pa_check_signing_reason_key_readable_by_all'] = 'elke gebruiker van de server kan de sleutel lezen.';
$lang['c2pa_check_signing_reason_key_type'] = 'het type sleutel van het certificaat is niet bruikbaar voor Content '
    . 'Credentials.';
$lang['c2pa_check_signing_reason_test_signature'] = 'een proefhandtekening mislukte; controleer of de sleutel bij het '
    . 'certificaat hoort.';

// SPEC-029 AC1: the choice clean and sign.
$lang['c2pa_check_guard_clean_sign'] = 'Opschonen en ondertekenen';
$lang['c2pa_check_guard_clean_sign_unavailable'] = 'Opschonen en ondertekenen kan alleen worden gekozen als '
    . 'ondertekenen werkt:';
$lang['c2pa_check_guard_clean_sign_broken'] = 'Ondertekenen werkt niet meer, dus te beoordelen bestanden worden '
    . 'geblokkeerd:';

// SPEC-029 AC8: the resource page and the setup page with clean and sign.
$lang['c2pa_check_guard_signed'] = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, '
    . 'met Content Credentials van %s.';
$lang['c2pa_check_guard_clean_sign_does'] = 'Met Opschonen en ondertekenen worden bestanden opgeschoond zoals bij '
    . 'Opschonen en daarna ondertekend met het certificaat hieronder. De kopie verwijst niet naar het origineel. '
    . 'Met een test- of zelfgemaakt certificaat ziet iedereen die het bestand controleert een onbekende '
    . 'ondertekenaar.';

// SPEC-030 AC8: the resource page, the panel and the setup page with the link to the original.
$lang['c2pa_check_guard_linked'] = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, '
    . 'met Content Credentials van %s, gekoppeld aan het origineel. De namen van eerdere ondertekenaars en eerdere '
    . 'titels blijven zichtbaar.';
$lang['c2pa_check_link_panel_linked'] = 'Downloads door gebruikers krijgen een kopie gekoppeld aan het origineel.';
$lang['c2pa_check_link_panel_unlinked'] = 'Downloads door gebruikers krijgen een kopie zonder koppeling:';
$lang['c2pa_check_link_reason_no_credentials'] = 'het origineel heeft geen Content Credentials.';
$lang['c2pa_check_link_reason_not_valid'] = 'de Content Credentials van het origineel zijn niet geldig.';
$lang['c2pa_check_link_reason_action_text'] = 'de tekst van een eerdere actie kan niet worden verwijderd.';

// SPEC-031: bestanden die een serienummer of het certificaat van een ondertekenaar delen
$lang['c2pa_check_same_serial'] = 'Deelt een serienummer van camera of lens met %d andere bestanden.';
$lang['c2pa_check_same_serial_one'] = 'Deelt een serienummer van camera of lens met 1 ander bestand.';
$lang['c2pa_check_same_certificate'] = 'Deelt het certificaat van een ondertekenaar met %d andere bestanden.';
$lang['c2pa_check_same_certificate_one'] = 'Deelt het certificaat van een ondertekenaar met 1 ander bestand.';
$lang['c2pa_check_same_organization'] = 'Organisatie in het certificaat: %s.';
$lang['c2pa_check_same_organizations'] = 'Organisaties in de certificaten: %s.';
$lang['c2pa_check_same_show'] = 'Toon deze bestanden';
$lang['c2pa_check_search_same'] = 'Bestanden die een serienummer of certificaat delen met bestand %s';
$lang['c2pa_check_report_same'] = 'Gedeelde serienummers en certificaten';
$lang['c2pa_check_report_same_collection'] = 'Bestanden die een serienummer of het certificaat van een ondertekenaar '
    . 'delen met een ander bestand in deze collectie.';
$lang['c2pa_check_report_same_library'] = 'Bestanden die een serienummer of het certificaat van een ondertekenaar '
    . 'delen met een ander bestand in de bibliotheek.';
$lang['c2pa_check_report_same_resources'] = 'Bestanden';
$lang['c2pa_check_report_same_largest'] = 'Grootste groep';
$lang['c2pa_check_report_same_serial'] = 'Serienummer van camera of lens';
$lang['c2pa_check_report_same_certificate'] = 'Certificaat van een ondertekenaar';
$lang['c2pa_check_report_same_unreadable'] = 'Welke bestanden een serienummer of certificaat delen, kon niet worden '
    . 'gelezen.';
// SPEC-032: het rapport voor de privacyfunctionaris
$lang['c2pa_check_officer_title'] = 'Rapport voor de privacyfunctionaris';
$lang['c2pa_check_officer_intro'] = 'Deze pagina zet bij elkaar wat de module weet over persoonsgegevens in de '
    . 'bestanden, op de datum hieronder. Ze toont aantallen en soorten, nooit een waarde.';
$lang['c2pa_check_officer_made_at'] = 'Gemaakt op';
$lang['c2pa_check_officer_scope'] = 'Reikwijdte';
$lang['c2pa_check_officer_library'] = 'De bibliotheek';
$lang['c2pa_check_officer_collection'] = 'Collectie: %s';
$lang['c2pa_check_officer_plugin'] = 'Versie van de module';
$lang['c2pa_check_officer_verifier'] = 'Versie van de verifier';
$lang['c2pa_check_officer_profile'] = 'Profiel';
$lang['c2pa_check_officer_unknown'] = 'onbekend';
$lang['c2pa_check_officer_checked'] = 'Gecontroleerd';
$lang['c2pa_check_officer_checked_note'] = 'Elk bestand wordt gecontroleerd bij het uploaden. Bestanden die er al '
    . 'waren vóór de module, controleert de cron-taak van ResourceSpace; tot die tijd is er niets over bekend.';
$lang['c2pa_check_officer_personal'] = 'Persoonsgegevens';
$lang['c2pa_check_officer_personal_note'] = 'Hoeveel bronnen elke soort persoonsgegevens bevatten, in het bestand '
    . 'of in de Content Credentials, met het niveau dat het gekozen profiel eraan geeft. Het niveau geeft aan wat u '
    . 'het eerst moet bekijken; het is de eigen keuze van de module, geen juridisch oordeel.';
$lang['c2pa_check_officer_level'] = 'Niveau';
$lang['c2pa_check_officer_levels'] = 'Bronnen naar hun hoogste niveau';
$lang['c2pa_check_officer_map'] = 'GPS-locatie overgenomen als kaartpositie, die iedereen ziet die de bron bekijkt:';
$lang['c2pa_check_officer_unreadable'] = 'De opgeslagen resultaten konden niet worden gelezen.';
$lang['c2pa_check_officer_reviewed_note'] = 'Bronnen met persoonsgegevens, of met Content Credentials die niet '
    . 'kloppen, zijn beoordeeld als iemand met het recht '
    . 'daartoe ze zo heeft gemarkeerd. Een markering telt niet meer als het '
    . 'bestand, of wat erin gevonden is, sindsdien veranderd is.';
$lang['c2pa_check_officer_who'] = 'Wie beoordeelde';
$lang['c2pa_check_officer_reviewer'] = 'Beoordelaar';
$lang['c2pa_check_officer_together'] = 'Samen met andere';
$lang['c2pa_check_officer_first'] = 'Eerste';
$lang['c2pa_check_officer_last'] = 'Laatste';
$lang['c2pa_check_officer_removed_user'] = 'een verwijderde gebruiker';
$lang['c2pa_check_officer_nameless_user'] = 'een gebruiker zonder naam';
$lang['c2pa_check_officer_nobody'] = 'Hier heeft nog niemand een bron beoordeeld.';
$lang['c2pa_check_officer_marks_unreadable'] = 'De markeringen konden niet worden gelezen.';
$lang['c2pa_check_officer_who_unreadable'] = 'Wie beoordeelde, kon niet worden gelezen.';
$lang['c2pa_check_officer_downloads'] = 'Downloads';
$lang['c2pa_check_officer_downloads_note'] = 'Wat een download van het origineel door een gebruiker vandaag zou '
    . 'opleveren, voor de bronnen waarop de downloadinstelling werkt. Beheerders krijgen altijd het origineel. Dit '
    . 'is geen overzicht van wat er gedownload is: de module houdt dat niet bij.';
$lang['c2pa_check_officer_on'] = 'Aan';
$lang['c2pa_check_officer_off'] = 'Uit';
$lang['c2pa_check_officer_signing_broken'] = 'Ondertekenen werkt nu niet, dus al deze downloads worden '
    . 'geblokkeerd.';
$lang['c2pa_check_officer_guard_to_review'] = 'Niveau Hoog, niet beoordeeld';
$lang['c2pa_check_officer_guard_not_checked'] = 'Niet gecontroleerd, of de controle mislukte';
$lang['c2pa_check_officer_forms'] = 'Wat een download van een gebruiker oplevert';
$lang['c2pa_check_officer_form_original'] = 'Het origineel, zoals het is';
$lang['c2pa_check_officer_form_warned'] = 'Het origineel, na een waarschuwing';
$lang['c2pa_check_officer_form_blocked'] = 'Niets: geblokkeerd';
$lang['c2pa_check_officer_form_cleaned'] = 'Een kopie zonder persoonsgegevens in de metadata';
$lang['c2pa_check_officer_form_signed'] = 'Een kopie zonder persoonsgegevens, ondertekend door de organisatie';
$lang['c2pa_check_officer_form_linked'] = 'Een kopie zonder persoonsgegevens, ondertekend en gekoppeld aan het '
    . 'origineel';
$lang['c2pa_check_officer_form_blocked_format'] = 'Niets: het formaat kan niet worden opgeschoond';
$lang['c2pa_check_officer_copy_note'] = 'Een kopie wordt bij de download zelf gemaakt en gecontroleerd; lukt dat '
    . 'niet, dan wordt er niets verstuurd.';
$lang['c2pa_check_officer_limits'] = 'Wat dit rapport niet zegt';
$lang['c2pa_check_officer_limit_date'] = 'Het toont de stand op de datum hierboven, niet wat er eerder is '
    . 'gedownload.';
$lang['c2pa_check_officer_limit_values'] = 'Het toont welke soorten persoonsgegevens zijn gevonden, nooit de waarden '
    . 'zelf.';
$lang['c2pa_check_officer_limit_levels'] = 'De niveaus zijn de eigen keuze van de module, geen juridisch oordeel.';
$lang['c2pa_check_setup_same_off'] = 'Het vergelijken van serienummers en certificaten tussen bestanden staat uit: '
    . 'ResourceSpace heeft geen eigen geheime sleutel ($scramble_key is leeg of staat nog op de standaardwaarde). '
    . 'Stel er een in in het configuratiebestand van ResourceSpace om het aan te zetten.';
$lang['c2pa_check_guard_clean_sign_linked_does'] = 'Met Opschonen en ondertekenen worden bestanden opgeschoond '
    . 'zoals bij Opschonen en daarna ondertekend met het certificaat hieronder. Met een test- of zelfgemaakt '
    . 'certificaat ziet iedereen die het bestand controleert een onbekende ondertekenaar.';

// SPEC-030 AC1: the link to the original.
$lang['c2pa_check_link'] = 'Koppelen aan het origineel';
$lang['c2pa_check_link_does'] = 'Met Koppelen aan het origineel verwijst een ondertekende kopie naar de Content '
    . 'Credentials van het origineel, met alles verwijderd wat verwijderd kan worden. Iedereen die de kopie '
    . 'ontvangt, kan nog steeds de organisatie en naam van elke eerdere ondertekenaar en elke eerdere titel '
    . 'lezen. Bestanden waarin de plugin iets anders vindt, krijgen een kopie zonder koppeling.';

// SPEC-033: meerdere bronnen samen beoordelen.
$lang['c2pa_check_many_title'] = 'Samen beoordelen';
$lang['c2pa_check_many_note'] = 'Bronnen met dezelfde soorten gegevens, hoogstens 100 tegelijk. '
    . 'Bekijk elke bron voordat u die aanvinkt.';
$lang['c2pa_check_many_tick_all'] = 'Alles op deze pagina aanvinken';
$lang['c2pa_check_many_mark'] = 'Aangevinkte bronnen markeren als beoordeeld';
$lang['c2pa_check_many_download'] = 'Daarna kunnen gebruikers deze originelen downloaden zoals ze zijn, '
    . 'met de gegevens erin.';
$lang['c2pa_check_many_marked'] = '%n gemarkeerd als beoordeeld.';
$lang['c2pa_check_many_refused'] = '%n niet gemarkeerd, omdat ze zijn gewijzigd sinds u de pagina opende:';
$lang['c2pa_check_many_nothing'] = 'Er was niets aangevinkt.';
$lang['c2pa_check_many_undo'] = 'Deze markeringen weghalen';
$lang['c2pa_check_many_undone'] = '%n markeringen weggehaald.';
$lang['c2pa_check_many_next'] = 'Volgende 100';
$lang['c2pa_check_many_groups'] = 'Alle groepen';
$lang['c2pa_check_many_left_out'] = '%n niet getoond, omdat u ze niet mag openen.';
$lang['c2pa_check_many_no_preview'] = 'Geen voorbeeld';
$lang['c2pa_check_many_empty'] = 'In deze groep is niets meer te beoordelen.';

// SPEC-034: the permissions of a user group.
$lang['c2pa_check_permissions_title'] = 'Content Credentials en persoonsgegevens';
$lang['c2pa_check_permission_report'] = 'Kan de rapporten over persoonsgegevens lezen, ook over bronnen die men '
    . 'niet mag openen (nummers en soorten, nooit waarden)';
$lang['c2pa_check_permission_review'] = 'Kan ook bronnen beoordelen en de waarden zien in bestanden waartoe men '
    . 'volledige toegang heeft';

// SPEC-035: the setup page's section on trust lists (AC1, AC2, AC12).
$lang['c2pa_check_trust_title'] = 'Vertrouwenslijsten';
$lang['c2pa_check_trust_does'] = 'Een vertrouwenslijst zegt welke certificaatuitgevers u accepteert. '
    . '"Vertrouwd" betekent dat een van hen voor de ondertekenaar instaat, niet dat het beeld waar is.';
$lang['c2pa_check_trust_none'] = 'Er is geen vertrouwenslijst. Ondertekenaars worden niet gecontroleerd.';
$lang['c2pa_check_trust_unreadable'] = 'De vertrouwenslijsten kunnen niet worden gelezen.';
$lang['c2pa_check_trust_signers'] = 'Voor ondertekenaars';
$lang['c2pa_check_trust_timestamps'] = 'Voor tijdstempels';
$lang['c2pa_check_trust_kind'] = 'Gebruik';
$lang['c2pa_check_trust_form'] = 'Vorm';
$lang['c2pa_check_trust_certificates'] = 'Uitgevers';
$lang['c2pa_check_trust_issued'] = 'Datum van de lijst';
$lang['c2pa_check_trust_added'] = 'Toegevoegd';
$lang['c2pa_check_trust_sha256'] = 'SHA-256';
$lang['c2pa_check_trust_file'] = 'Vertrouwenslijst (JSON of PEM)';
$lang['c2pa_check_trust_add'] = 'Lijst toevoegen';
$lang['c2pa_check_trust_remove'] = 'Verwijderen';
$lang['c2pa_check_trust_old'] = 'Deze lijst is meer dan 90 dagen geleden toegevoegd en is mogelijk '
    . 'verouderd. Voeg de nieuwe versie toe en verwijder daarna deze.';
$lang['c2pa_check_trust_outcome_added'] = 'De lijst is toegevoegd.';
$lang['c2pa_check_trust_outcome_removed'] = 'De lijst is verwijderd.';
$lang['c2pa_check_trust_outcome_size'] = 'Het bestand is leeg of groter dan 1 MB.';
$lang['c2pa_check_trust_outcome_list'] = 'Dit is geen vertrouwenslijst die de plugin kan lezen (JSON of PEM).';
$lang['c2pa_check_trust_outcome_certificate'] = 'In deze lijst staat geen bruikbaar certificaat.';
$lang['c2pa_check_trust_outcome_many'] = 'In deze lijst staan meer dan 256 certificaten.';
$lang['c2pa_check_trust_outcome_key'] = 'Dit bestand bevat een privésleutel. Het is niet bewaard. '
    . 'Gebruik alleen certificaten.';
$lang['c2pa_check_trust_outcome_there'] = 'Deze lijst is er al voor dit gebruik.';
$lang['c2pa_check_trust_outcome_failed'] = 'Dat is niet gelukt. Er is niets veranderd.';
// AC7, AC11
$lang['c2pa_check_scan_trust_outdated'] = 'Nog opnieuw te controleren met de huidige vertrouwenslijsten: %n.';
$lang['c2pa_check_scan_trust_outdated_unknown'] = 'Het aantal bronnen dat nog opnieuw moet worden gecontroleerd met de '
    . 'huidige vertrouwenslijsten, kon niet worden gelezen.';
$lang['c2pa_check_trust_unusable'] = 'De vertrouwenslijsten kunnen niet worden gebruikt. Bestanden worden zonder '
    . 'lijst gecontroleerd. Verwijder de lijsten en voeg ze opnieuw toe.';
// AC8, AC10
$lang['c2pa_check_status_valid_unlisted'] = 'Content Credentials intact: het bestand is niet gewijzigd sinds het is '
    . 'ondertekend. De ondertekenaar staat niet op een vertrouwenslijst van deze organisatie; dat betekent niet dat '
    . 'er iets mis is.';
$lang['c2pa_check_link_reason_expired'] = 'het certificaat van het origineel is verlopen. Ontvangers zonder uw '
    . 'vertrouwenslijst zouden het origineel als verlopen zien.';

// SPEC-001 amendment 6: the file as a whole is not as signed, its parts are
$lang['c2pa_check_status_trusted_parts'] =
    'Content Credentials geverifieerd voor de delen in dit bestand; de ondertekenaar staat op een '
    . 'vertrouwenslijst. Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat '
    . 'erin zit wel. Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd.';
$lang['c2pa_check_status_valid_parts'] =
    'Content Credentials intact voor de delen in dit bestand. Het bestand als geheel is niet meer zoals '
    . 'het werd ondertekend, maar elk deel dat erin zit wel. Meestal betekent dit dat een optioneel deel, '
    . 'zoals extra beeldgegevens, is verwijderd. De ondertekenaar is niet gecontroleerd aan de hand van een '
    . 'vertrouwenslijst.';
$lang['c2pa_check_status_valid_unlisted_parts'] =
    'Content Credentials intact voor de delen in dit bestand. Het bestand als geheel is niet meer zoals '
    . 'het werd ondertekend, maar elk deel dat erin zit wel. Meestal betekent dit dat een optioneel deel, '
    . 'zoals extra beeldgegevens, is verwijderd. De ondertekenaar staat niet op een vertrouwenslijst van '
    . 'deze organisatie; dat betekent niet dat er iets mis is.';
$lang['c2pa_check_status_expired_parts'] =
    'Content Credentials aanwezig voor de delen in dit bestand, maar het certificaat van de ondertekenaar '
    . 'is verlopen. Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat erin '
    . 'zit wel. Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd.';
