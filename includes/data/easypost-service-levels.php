<?php
/**
 * EasyPost Service Levels Data File
 *
 * Extracted from settings.php in v2.0.0 for maintainability.
 * Returns an array of carrier.service => Display Label mappings.
 *
 * @package GytaBuyBack
 * @since 1.5.0
 * @see https://www.easypost.com/service-levels-and-parcels
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$easypost_service_levels = array();

// ─── USPS ────────────────────────────────────────────────
$easypost_service_levels['usps.ParcelSelect']   = 'USPS - ParcelSelect';
$easypost_service_levels['usps.Priority']        = 'USPS - Priority';
$easypost_service_levels['usps.Express']          = 'USPS - Express';

// ─── UPS ─────────────────────────────────────────────────
$easypost_service_levels['ups.Ground']            = 'UPS - Ground';
$easypost_service_levels['ups.UPSStandard']       = 'UPS - UPSStandard';
$easypost_service_levels['ups.UPSSaver']          = 'UPS - UPSSaver';
$easypost_service_levels['ups.Express']           = 'UPS - Express';
$easypost_service_levels['ups.ExpressPlus']       = 'UPS - ExpressPlus';
$easypost_service_levels['ups.Expedited']         = 'UPS - Expedited';
$easypost_service_levels['ups.NextDayAir']        = 'UPS - NextDayAir';
$easypost_service_levels['ups.NextDayAirSaver']   = 'UPS - NextDayAirSaver';
$easypost_service_levels['ups.2ndDayAir']         = 'UPS - 2ndDayAir';
$easypost_service_levels['ups.3DaySelect']        = 'UPS - 3DaySelect';

// ─── FedEx ───────────────────────────────────────────────
$easypost_service_levels['fedex.FEDEX_GROUND']          = 'FedEx - FEDEX_GROUND';
$easypost_service_levels['fedex.FEDEX_2_DAY']           = 'FedEx - FEDEX_2_DAY';
$easypost_service_levels['fedex.FEDEX_EXPRESS_SAVER']   = 'FedEx - FEDEX_EXPRESS_SAVER';
$easypost_service_levels['fedex.STANDARD_OVERNIGHT']    = 'FedEx - STANDARD_OVERNIGHT';
$easypost_service_levels['fedex.GROUND_HOME_DELIVERY']  = 'FedEx - GROUND_HOME_DELIVERY';

// ─── Australia Post ──────────────────────────────────────
$easypost_service_levels['AustraliaPost.ExpressPost']     = 'AustraliaPost - ExpressPost';
$easypost_service_levels['AustraliaPost.ParcelPost']      = 'AustraliaPost - ParcelPost';
$easypost_service_levels['AustraliaPost.ParcelPostExtra'] = 'AustraliaPost - ParcelPostExtra';

// ─── Canada Post ─────────────────────────────────────────
$easypost_service_levels['canadapost.RegularParcel']       = 'CanadaPost - RegularParcel';
$easypost_service_levels['canadapost.ExpeditedParcel']     = 'CanadaPost - ExpeditedParcel';
$easypost_service_levels['canadapost.Xpresspost']          = 'CanadaPost - Xpresspost';
$easypost_service_levels['canadapost.XpresspostCertified'] = 'CanadaPost - XpresspostCertified';
$easypost_service_levels['canadapost.Priority']            = 'CanadaPost - Priority';

// ─── Deutsche Post ───────────────────────────────────────
$easypost_service_levels['DeutschePost.PacketPlus'] = 'DeutschePost - PacketPlus';

// ─── DHL Express ─────────────────────────────────────────
$dhl_express_services = array(
    'BreakBulkEconomy', 'BreakBulkExpress', 'DomesticEconomySelect',
    'DomesticExpress', 'DomesticExpress1030', 'DomesticExpress1200',
    'EconomySelect', 'EconomySelectNonDoc', 'EuroPack', 'EuropackNonDoc',
    'Express1030', 'Express1030NonDoc', 'Express1200NonDoc', 'Express1200',
    'Express900', 'Express900NonDoc', 'ExpressEasy', 'ExpressEasyNonDoc',
    'ExpressEnvelope', 'ExpressWorldwide', 'LogisticsServices',
    'SameDay', 'SecureLine', 'SprintLine',
);
foreach ( $dhl_express_services as $service ) {
    $easypost_service_levels[ 'DHLExpress.' . $service ] = 'DHL Express - ' . $service;
}

// ─── DHL eCommerce Solutions ─────────────────────────────
$dhl_ecs_services = array(
    'DHLParcelExpedited', 'DHLParcelExpeditedMax', 'DHLParcelGround',
    'DHLBPMExpedited', 'DHLBPMGround',
    'DHLParcelInternationalDirect', 'DHLParcelInternationalStandard',
    'DHLPacketInternational',
    'DHLParcelInternationalDirectPriority', 'DHLParcelInternationalDirectStandard',
);
foreach ( $dhl_ecs_services as $service ) {
    $easypost_service_levels[ 'DhlEcs.' . $service ] = 'DHL eCommerce Solutions - ' . $service;
}

// ─── DPD ─────────────────────────────────────────────────
$dpd_services = array( 'DPDCLASSIC', 'DPDEXPRESS', 'DPDPARCELLETTER', 'DPDPARCELLETTERPLUS', 'DPDINTERNATIONALMAIL' );
foreach ( $dpd_services as $service ) {
    $easypost_service_levels[ 'DPD.' . $service ] = 'DPD - ' . $service;
}

// ─── Estafeta ────────────────────────────────────────────
$easypost_service_levels['Estafeta.NextDay'] = 'Estafeta - NextDay';
$easypost_service_levels['Estafeta.Ground']  = 'Estafeta - Ground';
$easypost_service_levels['Estafeta.TwoDay']  = 'Estafeta - TwoDay';

// ─── Royal Mail ──────────────────────────────────────────
$royal_mail_services = array(
    '1stClass', '1stClassSignedFor', '2ndClass', '2ndClassSignedFor',
    'RoyalMail24', 'RoyalMail24SignedFor', 'RoyalMail48', 'RoyalMail48SignedFor',
    'SpecialDeliveryGuaranteed1pm', 'SpecialDeliveryGuaranteed9am',
    'StandardLetter1stClass', 'StandardLetter1stClassSignedFor',
    'StandardLetter2ndClass', 'StandardLetter2ndClassSignedFor',
    'Tracked24', 'Tracked24Signature', 'Tracked48', 'Tracked48Signature',
);
foreach ( $royal_mail_services as $service ) {
    $easypost_service_levels[ 'royalmail.' . $service ] = 'RoyalMail - ' . $service;
}

// ─── Parcelforce ─────────────────────────────────────────
$parcelforce_services = array(
    'Express9', 'Express9Secure', 'Express9CourierPack',
    'Express10', 'Express10Secure', 'Express10Exchange', 'Express10SecureExchange', 'Express10CourierPack',
    'ExpressAM', 'ExpressAMSecure', 'ExpressAMExchange', 'ExpressAMSecureExchange', 'ExpressAMCourierPack',
    'ExpressPM', 'ExpressPMSecure',
    'Express24', 'Express24Large', 'Express24Secure', 'Express24Exchange', 'Express24SecureExchange', 'Express24CourierPack',
    'Express48', 'Express48Large',
    'ParcelRiderPlus',
    'GlobalBulkDirect', 'GlobalExpress', 'GlobalExpressEnvelopeDelivery', 'GlobalExpressPackDelivery',
    'GlobalValue', 'GlobalPriority', 'GlobalPriorityReturns',
    'EuroPriorityHome', 'EuroPriorityBusiness',
    'IrelandExpress',
);
foreach ( $parcelforce_services as $service ) {
    $easypost_service_levels[ 'parcelforce.' . $service ] = 'Parcelforce - ' . $service;
}

// ─── Interlink Express ───────────────────────────────────
$interlinkexpress_services = array(
    'InterlinkAirClassicInternationalAir', 'InterlinkAirExpressInternationalAir',
    'InterlinkExpresspak1By10:30', 'InterlinkExpresspak1By12', 'InterlinkExpresspak1NextDay',
    'InterlinkExpresspak1Saturday', 'InterlinkExpresspak1SaturdayBy10:30', 'InterlinkExpresspak1SaturdayBy12',
    'InterlinkExpresspak1Sunday', 'InterlinkExpresspak1SundayBy12',
    'InterlinkExpresspak5By10', 'InterlinkExpresspak5By10:30', 'InterlinkExpresspak5By12', 'InterlinkExpresspak5NextDay',
    'InterlinkExpresspak5Saturday', 'InterlinkExpresspak5SaturdayBy10', 'InterlinkExpresspak5SaturdayBy10:30', 'InterlinkExpresspak5SaturdayBy12',
    'InterlinkExpresspak5Sunday', 'InterlinkExpresspak5SundayBy12',
    'InterlinkFreightBy10', 'InterlinkFreightBy12', 'InterlinkFreightNextDay',
    'InterlinkFreightSaturday', 'InterlinkFreightSaturdayBy10', 'InterlinkFreightSaturdayBy12',
    'InterlinkFreightSunday', 'InterlinkFreightSundayBy12',
    'InterlinkParcelBy10', 'InterlinkParcelBy10:30', 'InterlinkParcelBy12',
    'InterlinkParcelDpdEuropeByRoad', 'InterlinkParcelNextDay',
    'InterlinkParcelReturn', 'InterlinkParcelReturnToShop',
    'InterlinkParcelSaturday', 'InterlinkParcelSaturdayBy10', 'InterlinkParcelSaturdayBy10:30', 'InterlinkParcelSaturdayBy12',
    'InterlinkParcelShipToShop', 'InterlinkParcelSunday', 'InterlinkParcelSundayBy12',
    'InterlinkParcelTwoDay', 'InterlinkPickupParcelDpdEuropeByRoad',
);
foreach ( $interlinkexpress_services as $service ) {
    $easypost_service_levels[ 'interlinkexpress.' . $service ] = 'Interlink Express - ' . $service;
}

// Sort alphabetically by label
asort( $easypost_service_levels );

return $easypost_service_levels;
