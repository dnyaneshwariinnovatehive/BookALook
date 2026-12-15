import '../widgets/bank_details_fields.dart';

/// A salon a collaborator is building, as it exists on the device.
///
/// Collaborators work inside other people's salons, where the signal is
/// whatever the building allows. So the draft — not the server — is the thing
/// being edited: every change is written to disk, and the submission is a
/// separate act that may fail and be retried without anything being lost.
///
/// Photos are held as file paths into the app's own documents directory rather
/// than the camera's temp folder, because a temp file is gone by the time the
/// signal comes back.
class OnboardingDraft {
  /// The assignment this draft belongs to. If this is a direct onboarding without
  /// an enquiry, this contains a direct identifier e.g. `direct_<timestamp>` or `direct_<salonId>`.
  final String enquiryId;

  /// Optional: set if editing an existing submitted salon.
  String? editingSalonId;
  String? deletionRequestId;
  String? deletionReviewNote;
  bool deletionApproved = false;

  bool get isDirect => enquiryId.startsWith('direct') || enquiryId.isEmpty;

  // Owner — prefilled from the enquiry, correctable on site.
  String ownerName;
  String ownerPhone;
  String ownerEmail;

  // Salon profile.
  String salonName;
  String description;
  String address;
  String? cityId;
  String cityLabel;
  // The locality. Customers browse by it and collaborators are matched on it,
  // so a salon submitted without one is invisible to both.
  String? subAreaId;
  String subAreaLabel;
  String pincode;
  String salonPhone;
  String genderFocus;
  double? latitude;
  double? longitude;

  /// Seven entries, Sunday first. Always a full week — a day left out would be
  /// ambiguous, and the server reads a missing day as closed.
  List<DraftWorkingDay> workingHours;

  /// Optional. A salon can be submitted as a profile alone and have its menu
  /// priced by the owner later.
  List<DraftService> services;

  /// Absolute paths to photos copied into app storage.
  List<String> photoPaths;
  int coverIndex;

  /// Optional bank details for settlements. A salon is submitted, approved
  /// and goes live without them; the owner can add them later.
  String bankHolder;
  String bankName;
  String bankAccount;
  String bankIfsc;
  String bankUpi;

  /// What is already on file (from the website form or an earlier
  /// submission), masked — e.g. "HDFC Bank •••• 6789". A blank account number
  /// keeps it.
  String savedBankSummary;
  bool hasSavedBankAccount;

  /// Registration preferences (commercial model & plan preference)
  String? preferredPlanId;
  String preferredCommercialModel;
  double? requestedCommissionPercentage;

  /// How many photos the salon already has on the server.
  ///
  /// Only ever non-zero on an edit. The device does not hold those files and the
  /// server leaves its gallery alone when a submission carries none, so they
  /// satisfy the "needs a photo" rule without having to be re-taken. Without
  /// this, correcting a typo would demand re-photographing the whole salon.
  int existingPhotoCount;

  /// Set once the draft has been handed to the server and accepted, so a
  /// synced draft can be cleared rather than replayed forever.
  bool submitted;

  /// Whether the user has explicitly clicked Submit and this draft is queued
  /// for background submission (e.g. offline when submitted). In-progress drafts
  /// being actively edited must NEVER be auto-submitted in the background.
  bool queuedForSubmission;

  /// Why the last submission attempt failed, if it did. Shown to the
  /// collaborator so a validation problem does not look like a dead queue.
  String? lastError;

  DateTime updatedAt;

  OnboardingDraft({
    required this.enquiryId,
    this.editingSalonId,
    this.deletionRequestId,
    this.deletionReviewNote,
    this.ownerName = '',
    this.ownerPhone = '',
    this.ownerEmail = '',
    this.salonName = '',
    this.description = '',
    this.address = '',
    this.cityId,
    this.cityLabel = '',
    this.subAreaId,
    this.subAreaLabel = '',
    this.pincode = '',
    this.salonPhone = '',
    this.genderFocus = 'Unisex',
    this.latitude,
    this.longitude,
    List<DraftWorkingDay>? workingHours,
    List<DraftService>? services,
    List<String>? photoPaths,
    this.coverIndex = 0,
    this.preferredPlanId,
    this.preferredCommercialModel = '',
    this.requestedCommissionPercentage,
    this.bankHolder = '',
    this.bankName = '',
    this.bankAccount = '',
    this.bankIfsc = '',
    this.bankUpi = '',
    this.savedBankSummary = '',
    this.hasSavedBankAccount = false,
    this.existingPhotoCount = 0,
    this.submitted = false,
    this.queuedForSubmission = false,
    this.lastError,
    DateTime? updatedAt,
  })  : workingHours = workingHours ?? DraftWorkingDay.defaultWeek(),
        services = services ?? [],
        photoPaths = photoPaths ?? [],
        updatedAt = updatedAt ?? DateTime.now();

  /// A new draft seeded with what the enquiry already told us, so the
  /// collaborator confirms rather than retypes.
  factory OnboardingDraft.fromEnquiry(Map<String, dynamic> enquiry) {
    return OnboardingDraft(
      enquiryId: enquiry['id'].toString(),
      editingSalonId: enquiry['salon_id']?.toString(),
      ownerName: enquiry['owner_name']?.toString() ?? '',
      ownerPhone: enquiry['phone']?.toString() ?? '',
      salonName: enquiry['salon_name']?.toString() ?? '',
      cityLabel: enquiry['city']?.toString() ?? '',
    ).._takeBankDetails(enquiry['bank_details']);
  }

  /// Prefill from the server's masked bank details. The account number itself
  /// never comes back; only that one is saved.
  void _takeBankDetails(dynamic raw) {
    if (raw is! Map) return;
    String s(String k) => raw[k]?.toString() ?? '';
    bankHolder = s('account_holder_name');
    bankName = s('bank_name');
    bankIfsc = s('ifsc');
    bankUpi = s('upi_id');
    bankAccount = '';
    final last4 = s('account_number_last4');
    hasSavedBankAccount = last4.isNotEmpty;
    savedBankSummary = hasSavedBankAccount ? '${bankName.isEmpty ? 'Account' : bankName} •••• $last4' : '';
  }

  /// A fresh direct onboarding draft without an enquiry.
  factory OnboardingDraft.direct({String? salonId}) {
    final id = salonId != null && salonId.isNotEmpty
        ? 'direct_$salonId'
        : 'direct_${DateTime.now().millisecondsSinceEpoch}';
    return OnboardingDraft(
      enquiryId: id,
      editingSalonId: salonId,
    );
  }

  /// Refill a draft from a salon that was already submitted and sent back.
  ///
  /// Photos are deliberately not restored: the device no longer holds the
  /// files, and the server replaces the whole gallery on resubmission. A
  /// correction that needs different photos takes them again; one that does not
  /// leaves the list empty, which the server reads as "leave the gallery alone".
  void restoreFrom(Map<String, dynamic> salon) {
    ownerName = salon['owner_name']?.toString() ?? ownerName;
    ownerPhone = salon['owner_phone']?.toString() ?? ownerPhone;
    ownerEmail = salon['owner_email']?.toString() ?? '';
    _takeBankDetails(salon['bank_details']);
    salonName = salon['salon_name']?.toString() ?? salonName;
    description = salon['description']?.toString() ?? '';
    address = salon['address']?.toString() ?? '';
    cityId = salon['city_id']?.toString();
    subAreaId = salon['sub_area_id']?.toString();
    pincode = salon['pincode']?.toString() ?? '';
    salonPhone = salon['salon_phone']?.toString() ?? '';
    genderFocus = salon['gender_focus']?.toString() ?? 'Unisex';
    latitude = (salon['latitude'] as num?)?.toDouble();
    longitude = (salon['longitude'] as num?)?.toDouble();

    preferredPlanId = salon['preferred_plan_id']?.toString() ?? preferredPlanId;
    preferredCommercialModel = salon['preferred_commercial_model']?.toString() ?? preferredCommercialModel;
    requestedCommissionPercentage = (salon['requested_commission_percentage'] as num?)?.toDouble() ?? requestedCommissionPercentage;
    if (salon['id'] != null) {
      editingSalonId = salon['id']?.toString();
    }

    final hours = salon['working_hours'] as List?;
    if (hours != null && hours.isNotEmpty) {
      // Merged into a full week rather than replacing it, so a salon stored
      // with only its open days still comes back as seven rows.
      final week = DraftWorkingDay.defaultWeek();
      for (final raw in hours) {
        final day = Map<String, dynamic>.from(raw as Map);
        final index = day['day_of_week'] as int;
        week[index] = DraftWorkingDay(
          dayOfWeek: index,
          isClosed: day['is_closed'] == true,
          openTime: day['open_time']?.toString() ?? '10:00',
          closeTime: day['close_time']?.toString() ?? '20:00',
        );
      }
      workingHours = week;
    }

    final rawServices = (salon['services'] as List? ?? []);
    final seenTemplateIds = <String>{};
    final seenCustomIdentities = <String>{};
    final dedupedServices = <DraftService>[];

    for (final raw in rawServices) {
      final s = DraftService.fromJson(Map<String, dynamic>.from(raw as Map));
      if (s.templateId != null && s.templateId!.isNotEmpty) {
        if (seenTemplateIds.add(s.templateId!)) {
          dedupedServices.add(s);
        }
      } else {
        final identity = '${s.categoryName.trim().toLowerCase()}::${s.name.trim().toLowerCase()}';
        if (seenCustomIdentities.add(identity)) {
          dedupedServices.add(s);
        }
      }
    }

    services = dedupedServices;

    existingPhotoCount = (salon['photo_urls'] as List?)?.length ?? 0;
  }

  /// Everything the profile needs before it can go to SuperAdmin.
  ///
  /// The bar is "a customer could make a decision from this page": a name, a
  /// location, opening hours, a way to reach the salon, and at least one photo.
  /// The description, owner's email, GPS pin, and service menu are optional.
  bool get isComplete => missingFields.isEmpty;

  /// Every required field still blank, phrased for a person. Drives both the
  /// per-step gate and the review card, so the two can never disagree.
  List<String> get missingFields => [
        ...missingOn(0),
        ...missingOn(1),
        ...missingOn(2),
      ];

  /// What is missing on one step of the form. Step 3 (services) has nothing
  /// required on it by design.
  List<String> missingOn(int step) => switch (step) {
        0 => [
            if (salonName.trim().isEmpty) 'Salon name',
            if (ownerName.trim().isEmpty) 'Owner name',
            if (!_isPhone(ownerPhone)) 'Owner phone (10 digits)',
            if (preferredCommercialModel.trim().isEmpty) 'Commercial model',
            if (preferredCommercialModel == 'commission' &&
                (requestedCommissionPercentage == null ||
                    requestedCommissionPercentage! < 0 ||
                    requestedCommissionPercentage! > 100))
              'Requested commission rate (0-100%)',
            ...bankProblems,
          ],
        1 => [
            if (address.trim().isEmpty) 'Street address',
            if (cityId == null) 'City',
            if (subAreaId == null) 'Area',
            if (!_isPincode(pincode)) 'Pincode (6 digits)',
            if (photoPaths.isEmpty && existingPhotoCount == 0) 'At least one photo (with main cover selected)',
          ],
        2 => [
            if (workingHours.every((day) => day.isClosed)) 'At least one open day',
            if (!workingHours.every((day) => day.isValid))
              'Closing time after opening time on every open day',
          ],
        _ => const [],
      };

  /// Bank details are optional, but what is entered has to be usable: valid
  /// values, and the four transfer fields together or not at all.
  List<String> get bankProblems {
    final problems = <String>[
      if (BankDetailsRules.holder(bankHolder) != null) 'Bank: account holder name',
      if (BankDetailsRules.bankName(bankName) != null) 'Bank: bank name',
      if (BankDetailsRules.account(bankAccount) != null) 'Bank: account number (9 to 18 digits)',
      if (BankDetailsRules.ifsc(bankIfsc) != null) 'Bank: IFSC code',
      if (BankDetailsRules.upi(bankUpi) != null) 'Bank: UPI ID',
    ];
    final started = bankHolder.trim().isNotEmpty ||
        bankName.trim().isNotEmpty ||
        bankIfsc.trim().isNotEmpty ||
        bankAccount.trim().isNotEmpty;
    final complete = bankHolder.trim().isNotEmpty &&
        bankName.trim().isNotEmpty &&
        bankIfsc.trim().isNotEmpty &&
        (bankAccount.trim().isNotEmpty || hasSavedBankAccount);
    if (started && !complete) {
      problems.add('Bank: fill holder, bank, account number and IFSC together (or leave them empty)');
    }
    return problems;
  }

  static bool _isPhone(String value) =>
      RegExp(r'^\d{10,15}$').hasMatch(value.trim().replaceAll(RegExp(r'[\s-]'), ''));

  static bool _isPincode(String value) => RegExp(r'^\d{6}$').hasMatch(value.trim());

  Map<String, dynamic> toJson() => {
        'enquiry_id': enquiryId,
        'editing_salon_id': editingSalonId,
        'deletion_request_id': deletionRequestId,
        'deletion_review_note': deletionReviewNote,
        'owner_name': ownerName,
        'owner_phone': ownerPhone,
        'owner_email': ownerEmail,
        'salon_name': salonName,
        'description': description,
        'address': address,
        'city_id': cityId,
        'city_label': cityLabel,
        'sub_area_id': subAreaId,
        'sub_area_label': subAreaLabel,
        'pincode': pincode,
        'salon_phone': salonPhone,
        'gender_focus': genderFocus,
        'latitude': latitude,
        'longitude': longitude,
        'working_hours': workingHours.map((d) => d.toJson()).toList(),
        'services': services.map((s) => s.toJson()).toList(),
        'photo_paths': photoPaths,
        'cover_index': coverIndex,
        'preferred_plan_id': preferredPlanId,
        'preferred_commercial_model': preferredCommercialModel,
        'requested_commission_percentage': requestedCommissionPercentage,
        'bank_holder': bankHolder,
        'bank_name': bankName,
        'bank_account': bankAccount,
        'bank_ifsc': bankIfsc,
        'bank_upi': bankUpi,
        'saved_bank_summary': savedBankSummary,
        'has_saved_bank_account': hasSavedBankAccount,
        'existing_photo_count': existingPhotoCount,
        'submitted': submitted,
        'queued_for_submission': queuedForSubmission,
        'last_error': lastError,
        'updated_at': updatedAt.toIso8601String(),
      };

  factory OnboardingDraft.fromJson(Map<String, dynamic> json) => OnboardingDraft(
        enquiryId: json['enquiry_id'].toString(),
        editingSalonId: json['editing_salon_id']?.toString(),
        deletionRequestId: json['deletion_request_id']?.toString(),
        deletionReviewNote: json['deletion_review_note']?.toString(),
        ownerName: json['owner_name'] ?? '',
        ownerPhone: json['owner_phone'] ?? '',
        ownerEmail: json['owner_email'] ?? '',
        salonName: json['salon_name'] ?? '',
        description: json['description'] ?? '',
        address: json['address'] ?? '',
        cityId: json['city_id'],
        cityLabel: json['city_label'] ?? '',
        subAreaId: json['sub_area_id'],
        subAreaLabel: json['sub_area_label'] ?? '',
        pincode: json['pincode'] ?? '',
        salonPhone: json['salon_phone'] ?? '',
        genderFocus: json['gender_focus'] ?? 'Unisex',
        latitude: (json['latitude'] as num?)?.toDouble(),
        longitude: (json['longitude'] as num?)?.toDouble(),
        workingHours: (json['working_hours'] as List?)
            ?.map((d) => DraftWorkingDay.fromJson(Map<String, dynamic>.from(d)))
            .toList(),
        services: (json['services'] as List?)
            ?.map((s) => DraftService.fromJson(Map<String, dynamic>.from(s)))
            .toList(),
        photoPaths: (json['photo_paths'] as List?)?.map((p) => p.toString()).toList(),
        coverIndex: json['cover_index'] ?? 0,
        preferredPlanId: json['preferred_plan_id']?.toString(),
        preferredCommercialModel: json['preferred_commercial_model']?.toString() ?? '',
        requestedCommissionPercentage: (json['requested_commission_percentage'] as num?)?.toDouble(),
        bankHolder: json['bank_holder'] ?? '',
        bankName: json['bank_name'] ?? '',
        bankAccount: json['bank_account'] ?? '',
        bankIfsc: json['bank_ifsc'] ?? '',
        bankUpi: json['bank_upi'] ?? '',
        savedBankSummary: json['saved_bank_summary'] ?? '',
        hasSavedBankAccount: json['has_saved_bank_account'] == true,
        existingPhotoCount: json['existing_photo_count'] ?? 0,
        submitted: json['submitted'] == true,
        queuedForSubmission: json['queued_for_submission'] == true,
        lastError: json['last_error'],
        updatedAt: DateTime.tryParse(json['updated_at'] ?? '') ?? DateTime.now(),
      );

  /// The fields the submit endpoint expects, photos excluded — those travel as
  /// files alongside.
  Map<String, String> toFormFields() => {
        if (editingSalonId != null && editingSalonId!.isNotEmpty) 'salon_id': editingSalonId!,
        if (ownerName.trim().isNotEmpty) 'owner_name': ownerName.trim(),
        if (ownerPhone.trim().isNotEmpty) 'owner_phone': ownerPhone.trim(),
        if (ownerEmail.trim().isNotEmpty) 'owner_email': ownerEmail.trim(),
        'salon_name': salonName.trim(),
        if (description.trim().isNotEmpty) 'description': description.trim(),
        'address': address.trim(),
        'city_id': cityId ?? '',
        if (subAreaId case final String id) 'sub_area_id': id,
        if (pincode.trim().isNotEmpty) 'pincode': pincode.trim(),
        if (salonPhone.trim().isNotEmpty) 'salon_phone': salonPhone.trim(),
        'gender_focus': genderFocus,
        if (latitude != null) 'latitude': latitude.toString(),
        if (longitude != null) 'longitude': longitude.toString(),
        'cover_index': coverIndex.toString(),
        if (preferredPlanId != null && preferredPlanId!.isNotEmpty) 'preferred_plan_id': preferredPlanId!,
        'preferred_commercial_model': preferredCommercialModel,
        if (preferredCommercialModel == 'commission' && requestedCommissionPercentage != null)
          'requested_commission_percentage': requestedCommissionPercentage!.toString(),
        // Optional. A blank account number keeps the one on file.
        if (bankHolder.trim().isNotEmpty) 'bank_account_holder_name': bankHolder.trim(),
        if (bankName.trim().isNotEmpty) 'bank_name': bankName.trim(),
        if (bankAccount.trim().isNotEmpty) 'bank_account_number': BankDetailsRules.cleanAccount(bankAccount),
        if (bankIfsc.trim().isNotEmpty) 'bank_ifsc': BankDetailsRules.cleanIfsc(bankIfsc),
        if (bankUpi.trim().isNotEmpty) 'bank_upi_id': bankUpi.replaceAll(RegExp(r'\s'), ''),
      };
}

class DraftWorkingDay {
  final int dayOfWeek; // 0 = Sunday
  bool isClosed;
  String openTime; // HH:mm
  String closeTime;

  DraftWorkingDay({
    required this.dayOfWeek,
    this.isClosed = false,
    this.openTime = '10:00',
    this.closeTime = '20:00',
  });

  static const names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

  String get name => names[dayOfWeek];

  /// Sunday closed is the common shape and the least surprising default.
  static List<DraftWorkingDay> defaultWeek() =>
      List.generate(7, (day) => DraftWorkingDay(dayOfWeek: day, isClosed: day == 0));

  bool get isValid => isClosed || closeTime.compareTo(openTime) > 0;

  Map<String, dynamic> toJson() => {
        'day_of_week': dayOfWeek,
        'is_closed': isClosed,
        'open_time': isClosed ? null : openTime,
        'close_time': isClosed ? null : closeTime,
      };

  factory DraftWorkingDay.fromJson(Map<String, dynamic> json) => DraftWorkingDay(
        dayOfWeek: json['day_of_week'],
        isClosed: json['is_closed'] == true,
        openTime: json['open_time'] ?? '10:00',
        closeTime: json['close_time'] ?? '20:00',
      );
}

/// One line of the salon's menu: either a pick from the master catalog or
/// something the catalog has never heard of.
class DraftService {
  final String? templateId;
  final String name;
  final String categoryName;
  final int durationMinutes;
  double price;
  String description;

  /// Only set for a custom line — the catalog category it should be filed
  /// under, or 'new_custom' to create one.
  final String? categoryId;

  DraftService({
    this.templateId,
    required this.name,
    required this.categoryName,
    required this.durationMinutes,
    required this.price,
    this.description = '',
    this.categoryId,
  });

  bool get isCustom => templateId == null;

  Map<String, dynamic> toJson() => {
        'template_id': templateId,
        'name': name,
        'category_name': categoryName,
        'duration_minutes': durationMinutes,
        'price': price,
        'description': description,
        'category_id': categoryId,
      };

  factory DraftService.fromJson(Map<String, dynamic> json) => DraftService(
        templateId: json['template_id'],
        name: json['name'] ?? '',
        categoryName: json['category_name'] ?? '',
        durationMinutes: json['duration_minutes'] ?? 30,
        price: (json['price'] as num?)?.toDouble() ?? 0,
        description: json['description'] ?? '',
        categoryId: json['category_id'],
      );

  /// The shape the submit endpoint validates.
  Map<String, dynamic> toPayload() => isCustom
      ? {
          'custom_template_name': name,
          'estimated_duration_minutes': durationMinutes,
          'category_id': categoryId ?? 'new_custom',
          if (categoryId == null || categoryId == 'new_custom')
            'custom_category_name': categoryName,
          'price': price,
          if (description.trim().isNotEmpty) 'description': description.trim(),
        }
      : {
          'template_id': templateId,
          'price': price,
          if (description.trim().isNotEmpty) 'description': description.trim(),
        };
}
