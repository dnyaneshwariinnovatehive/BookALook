import 'dart:async';
import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:partner_app/theme/app_theme.dart';
import '../../../widgets/initials_avatar.dart';
import '../../../widgets/wallet_coin_pill.dart';
import '../../notifications_screen.dart';
import '../../../services/notification_service.dart';
import '../../qr_scanner_screen.dart';
import '../../../services/appointment_service.dart';
import '../../../services/staff_api.dart';
import '../../../services/salon_closure_api.dart';
import '../../../models/staff_models.dart';
import '../../../models/leave_models.dart';
import '../services/add_service_flow.dart';
import 'staff/add_staff_screen.dart';
import 'settings/salon_timings_screen.dart';
import '../close_day_sheet.dart';
import '../../../services/salon_settings_api.dart';
import '../../../services/insights_api.dart';
import '../../../models/admin_provider_models.dart';
import '../../../services/admin_provider_api.dart';
import 'staff/admin_provider_config_sheet.dart';
import '../../../utils/lifecycle_poller.dart';
import '../../../services/bank_details_api.dart';
import '../more/bank_details_screen.dart';
import '../../../services/salon_access_api.dart';
import '../../../widgets/location_permission_modal.dart';
import '../../../widgets/commission_dues_banner.dart';

class HomeTab extends StatefulWidget {
  final String salonId;
  final String salonName;
  final String? planName;
  final int? daysRemaining;
  final VoidCallback? onProfileTap;

  /// Overdue commission, for a Commission Model salon. Null otherwise.
  final CommissionDues? dues;

  const HomeTab({
    super.key,
    required this.salonId,
    this.salonName = '',
    this.planName,
    this.daysRemaining,
    this.dues,
    this.onProfileTap,
  });

  @override
  State<HomeTab> createState() => HomeTabState();
}

class HomeTabState extends State<HomeTab> {
  bool _isLoading = true;
  bool get isLoading => _isLoading;
  Future<void>? loadFuture;
  String _errorMessage = '';

  int _todaysAppts = 0;
  int _staffOnDuty = 0;
  int _onLeaveToday = 0;

  List<ProviderLeave> _pendingLeaves = [];
  bool _isClosedToday = false;
  String? _closureReason;

  List<StaffMember> _staff = [];
  Map<String, int> _providerLoads = {};
  bool _needsWorkingHours = false;
  SalonInsights? _insights;
  AdminProviderStatus? _adminStatus;
  int _myAppointmentsToday = 0;

  int _unreadNotifications = 0;

  /// Plan is live but the details BookALook pays settlements into are not.
  bool _bankDetailsMissing = false;

  LifecyclePoller? _poller;

  /// Whether the background poll is currently active.
  bool get isPolling => _poller?.isPolling ?? false;

  /// Called by the parent shell or tests to control tab visibility.
  void setActive(bool active) {
    _poller?.setActive(active);
  }

  /// Exposed for external manual refresh requests.
  Future<void> reload() async {
    await _fetchHomeData(silent: true);
    await _refreshUnreadCount();
  }

  @override
  void initState() {
    super.initState();
    final firstLoad = _fetchHomeData();
    loadFuture = firstLoad;
    // Once the home screen has loaded: remind the owner to pin the salon if
    // it is not on the map yet (at most once a day).
    firstLoad.whenComplete(() {
      if (mounted) LocationPermissionModal.checkAndShow(context, widget.salonId);
    });
    _refreshUnreadCount();
    _poller = LifecyclePoller(
      debugLabel: 'HomeTab',
      interval: const Duration(seconds: 12),
      autoStart: true,
      onPoll: ({bool silent = true}) async {
        if (mounted) {
          await _fetchHomeData(silent: silent);
          await _refreshUnreadCount();
        }
      },
    );
  }

  Future<void> _refreshUnreadCount() async {
    try {
      final count = await PartnerNotificationService.unreadCount();
      if (mounted && count != _unreadNotifications) {
        setState(() => _unreadNotifications = count);
      }
    } catch (_) {}
  }

  Future<void> _openNotifications() async {
    await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => const NotificationsScreen()),
    );
    if (mounted) _refreshUnreadCount();
  }

  @override
  void dispose() {
    _poller?.dispose();
    super.dispose();
  }

  Future<void> _fetchHomeData({bool silent = false}) async {
    if (!silent) {
      setState(() {
        _isLoading = true;
        _errorMessage = '';
      });
    }

    try {
      final now = DateTime.now();
      final todayStr = DateFormat('yyyy-MM-dd').format(now);

      // Fetch all required data concurrently
      final responses = await Future.wait([
        PartnerAppointmentService().getAppointments(widget.salonId, date: todayStr),
        StaffApi.fetchStaff(widget.salonId),
        StaffApi.fetchLeaves(widget.salonId),
        SalonClosureApi.upcomingClosures(widget.salonId),
        SalonSettingsApi.fetchWorkingHours(widget.salonId),
      ]);
      
      SalonInsights? insights;
      try {
        insights = await InsightsApi.fetch(widget.salonId);
      } catch (_) {}

      AdminProviderStatus? adminStatus;
      try {
        adminStatus = await AdminProviderApi.getStatus(widget.salonId);
      } catch (_) {}

      // The server decides: a live plan and the transfer details missing. A
      // failed check keeps whatever was showing rather than flashing it away.
      bool? bankMissing;
      try {
        bankMissing = (await BankDetailsApi.fetch(widget.salonId)).showMissingWarning;
      } catch (_) {}

      final appointments = responses[0] as List<dynamic>;
      final staff = responses[1] as List<StaffMember>;
      final leaves = responses[2] as List<ProviderLeave>;
      final closures = responses[3] as List<dynamic>;
      final workingHoursResponse = responses[4] as Map<String, dynamic>;

      if (!mounted) return;

      int apptsCount = 0;
      int myApptsToday = 0;
      final adminProviderId = adminStatus?.provider?.id;
      Map<String, int> providerLoads = {};
      
      // Calculate appointment stats
      for (var appt in appointments) {
        // Exclude cancelled or no-show if needed, assuming all returned are valid for now or filter by status
        final status = appt['status'];
        if (status != 'cancelled' && status != 'no_show') {
          apptsCount++;
          final pId = appt['appointed_provider_id']?.toString() ?? appt['serving_provider_id']?.toString();
          if (pId != null) {
            providerLoads[pId] = (providerLoads[pId] ?? 0) + 1;
            if (adminStatus?.isProviderEnabled == true && pId == adminProviderId) {
              myApptsToday++;
            }
          }
        }
      }

      // Calculate leave stats for today
      int onLeaveTodayCount = 0;
      List<ProviderLeave> pendingLeaves = [];
      
      for (var leave in leaves) {
        if (leave.leaveDate == todayStr && leave.status == 'approved') {
          onLeaveTodayCount++;
        }
        if (leave.status == 'pending') {
          pendingLeaves.add(leave);
        }
      }

      // Calculate staff on duty (active minus those on leave today)
      int staffOnDutyCount = 0;
      for (var member in staff) {
        if (member.isActive) {
          bool isOnLeave = leaves.any((l) => l.providerId == member.id && l.leaveDate == todayStr && l.status == 'approved');
          if (!isOnLeave) {
            staffOnDutyCount++;
          }
        }
      }

      // Check if closed today
      bool isClosedToday = false;
      String? closureReason;
      for (var c in closures) {
        if (c['date'] == todayStr) {
          isClosedToday = true;
          closureReason = c['reason'];
          break;
        }
      }

      setState(() {
        _todaysAppts = apptsCount;
        _staffOnDuty = staffOnDutyCount;
        _onLeaveToday = onLeaveTodayCount;
        _pendingLeaves = pendingLeaves;
        _isClosedToday = isClosedToday;
        _closureReason = closureReason;
        _staff = staff;
        _providerLoads = providerLoads;
        _needsWorkingHours = workingHoursResponse['is_default'] == true;
        _insights = insights;
        _adminStatus = adminStatus;
        _bankDetailsMissing = bankMissing ?? _bankDetailsMissing;
        _myAppointmentsToday = myApptsToday;
        _isLoading = false;
      });

    } catch (e) {
      if (mounted) {
        setState(() {
          _errorMessage = 'Failed to load dashboard data. Please try again.';
          _isLoading = false;
        });
      }
    }
  }

  /// Whoever asked. The staff tab reads the name out of `provider.user.name`
  /// while this one reads `provider.name`, so both shapes are tried.
  String _leaveProviderName(ProviderLeave leave) {
    final provider = leave.provider;
    if (provider != null) {
      final user = provider['user'];
      if (user is Map && user['name'] != null) return '${user['name']}';
      if (provider['name'] != null) return '${provider['name']}';
    }
    return 'This staff member';
  }

  /// Approving or rejecting is a permanent write on a staff record, and a
  /// rejection is what payroll picks up as unpaid leave, so the decision and
  /// its pay consequence are named before it is written.
  Future<void> _decideLeave(ProviderLeave leave, String status) async {
    final approving = status == 'approved';
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final heading = isDark ? AppTheme.darkTextHeading : AppTheme.lightTextHeading;
    final body = isDark ? AppTheme.darkTextBody : AppTheme.lightTextBody;
    final textLight = isDark ? AppTheme.darkTextLight : AppTheme.lightTextLight;
    final success = isDark ? AppTheme.darkSuccess : AppTheme.lightSuccess;
    final danger = isDark ? AppTheme.darkDanger : AppTheme.lightDanger;
    final dangerBg = isDark ? AppTheme.darkDangerBg : AppTheme.lightDangerBg;
    final softBg = isDark ? AppTheme.darkAccentSoft : AppTheme.lightAccentSoft;
    final surface = isDark ? AppTheme.darkSurface : AppTheme.lightSurface;

    final name = _leaveProviderName(leave);
    final isUnpaid = leave.leaveType == 'unpaid';
    final when = leave.isFullDay
        ? '${DateFormat('dd MMM yyyy').format(DateTime.parse(leave.leaveDate))} • Full Day'
        : '${DateFormat('dd MMM yyyy').format(DateTime.parse(leave.leaveDate))} • ${leave.startTime} - ${leave.endTime}';

    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        backgroundColor: surface,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
        title: Text(
          approving ? 'Approve this leave?' : 'Reject this leave?',
          style: TextStyle(fontWeight: FontWeight.bold, fontSize: 19, color: heading),
        ),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(name, style: TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: heading)),
            const SizedBox(height: 12),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text('When', style: TextStyle(fontSize: 14, color: body)),
                Flexible(
                  child: Text(when,
                      textAlign: TextAlign.right,
                      style: TextStyle(fontSize: 14, fontWeight: FontWeight.bold, color: heading)),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text('Leave type', style: TextStyle(fontSize: 14, color: body)),
                Text(isUnpaid ? 'Unpaid' : 'Paid',
                    style: TextStyle(fontSize: 14, fontWeight: FontWeight.bold, color: body)),
              ],
            ),
            if (leave.reason != null && leave.reason!.isNotEmpty) ...[
              const SizedBox(height: 6),
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text('Reason', style: TextStyle(fontSize: 14, color: body)),
                  Flexible(
                    child: Text(leave.reason!,
                        textAlign: TextAlign.right,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(fontSize: 14, fontWeight: FontWeight.bold, color: body)),
                  ),
                ],
              ),
            ],
            const SizedBox(height: 14),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: approving ? softBg : dangerBg,
                borderRadius: BorderRadius.circular(12),
              ),
              child: Text(
                approving
                    ? '$name is marked away for this period. Any bookings on it still need rescheduling.'
                    : isUnpaid
                        ? 'Rejected unpaid leave is deducted from $name\'s next salary.'
                        : '$name is marked as working this period, so any bookings on it stay as they are.',
                style: TextStyle(fontSize: 12.5, height: 1.4, color: approving ? body : danger),
              ),
            ),
            const SizedBox(height: 10),
            Text('This cannot be changed from the app afterwards.',
                style: TextStyle(fontSize: 12, color: textLight)),
          ],
        ),
        actionsPadding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text('Go back', style: TextStyle(color: body)),
          ),
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(
              approving ? 'Approve leave' : 'Reject leave',
              style: TextStyle(color: approving ? success : danger, fontWeight: FontWeight.bold),
            ),
          ),
        ],
      ),
    );

    if (confirmed != true) return;

    await _updateLeaveStatus(leave, status);
  }

  Future<void> _updateLeaveStatus(ProviderLeave leave, String newStatus) async {
    try {
      await StaffApi.updateLeaveStatus(widget.salonId, leave.id, newStatus);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(duration: const Duration(milliseconds: 2500), content: Text('Leave request ${newStatus == 'approved' ? 'approved' : 'rejected'}.')),
        );
        _fetchHomeData(silent: true);
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(duration: const Duration(milliseconds: 2500), content: Text('Failed to update leave status: $e')),
        );
      }
    }
  }

  Future<void> _openScanner(BuildContext context) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => QrScannerScreen(salonId: widget.salonId),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    
    return Scaffold(
      backgroundColor: Theme.of(context).colorScheme.surface,
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: () => _fetchHomeData(silent: false),
          color: AppTheme.accentColor,
          child: _isLoading 
            ? const Center(child: CircularProgressIndicator())
            : _errorMessage.isNotEmpty
              ? ListView(
                  children: [
                    SizedBox(height: MediaQuery.of(context).size.height * 0.4),
                    Center(child: Text(_errorMessage, style: const TextStyle(color: Colors.red))),
                    TextButton(onPressed: () => _fetchHomeData(), child: const Text('Retry'))
                  ],
                )
              : SingleChildScrollView(
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.all(20.0),
                  child: Column(
                     crossAxisAlignment: CrossAxisAlignment.start,
                     children: [
                       _buildHeader(isDark),
                       if (widget.dues != null && widget.dues!.showBanner) ...[
                         const SizedBox(height: 16),
                         CommissionDuesBanner(dues: widget.dues!, salonId: widget.salonId),
                       ],
                       if (widget.daysRemaining != null && widget.daysRemaining! <= 7) ...[
                         const SizedBox(height: 16),
                         Container(
                           padding: const EdgeInsets.all(12),
                           decoration: BoxDecoration(
                             color: Colors.red.withOpacity(0.1),
                             borderRadius: BorderRadius.circular(12),
                             border: Border.all(color: Colors.red.withOpacity(0.3)),
                           ),
                           child: Row(
                             children: [
                               const Icon(Icons.warning_amber_rounded, color: Colors.red, size: 20),
                               const SizedBox(width: 8),
                               Expanded(
                                 child: Text(
                                   'Your plan expires in ${widget.daysRemaining} days. Renew now to avoid interruption.',
                                   style: const TextStyle(color: Colors.red, fontSize: 13, fontWeight: FontWeight.bold),
                                 ),
                               ),
                             ],
                           ),
                         ),
                       ],
                       if (_bankDetailsMissing) ...[
                         const SizedBox(height: 16),
                         _buildBankDetailsWarning(),
                       ],
                       if (_needsWorkingHours) ...[
                         const SizedBox(height: 16),
                         _buildWorkingHoursPrompt(),
                       ],
                       if (_adminStatus?.isProviderEnabled == true && !_needsWorkingHours) ...[
                         if (!_adminStatus!.setupValidation.adminHoursConfigured) ...[
                           const SizedBox(height: 16),
                           _buildAdminHoursMissingPrompt(),
                         ],
                         if (!_adminStatus!.setupValidation.servicesAssigned) ...[
                           const SizedBox(height: 16),
                           _buildAdminServicesMissingPrompt(),
                         ],
                       ],
                       const SizedBox(height: 24),
                       _buildScanCard(),
                       const SizedBox(height: 24),
                       _buildTopStats(isDark),
                       if (_adminStatus?.isProviderEnabled == true) ...[
                         const SizedBox(height: 14),
                         _buildMyAdminTodayCard(isDark),
                       ],
                       if (_insights != null) ...[
                         const SizedBox(height: 24),
                         _buildBasicAnalytics(isDark),
                         if (_insights!.advanced && _insights!.peakHours != null) ...[
                           const SizedBox(height: 24),
                           _buildPeakHoursInsights(isDark),
                         ],
                       ],
                       const SizedBox(height: 24),
                       _buildQuickActions(isDark),
                       const SizedBox(height: 24),
                       _buildPendingLeavesOrClosure(isDark),
                       const SizedBox(height: 24),
                       _buildProviderLoad(isDark),
                       const SizedBox(height: 80), // Padding for bottom nav
                     ],
                  ),
                ),
        ),
      ),
    );
  }

  Widget _buildHeader(bool isDark) {
    final headingColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);
    final subColor = isDark ? AppTheme.darkTextBody : Colors.grey;
    final surfaceColor = isDark ? AppTheme.darkSurface : Colors.white;
    final iconColor = isDark ? AppTheme.darkTextHeading : Colors.black87;

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        // Flexible now that the right-hand side is wider: a long salon name
        // should shorten rather than overflow the row.
        Flexible(
          child: Row(
            children: [
              Tooltip(
                message: 'Open salon profile',
                child: InkWell(
                  onTap: widget.onProfileTap,
                  customBorder: const CircleBorder(),
                  child: const InitialsAvatar(name: 'Admin', radius: 24),
                ),
              ),
              const SizedBox(width: 12),
              Flexible(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Hi Admin 👋',
                      style: TextStyle(fontSize: 20, fontWeight: FontWeight.bold, color: headingColor),
                    ),
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            widget.salonName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(fontSize: 14, color: subColor),
                          ),
                        ),
                        if (widget.planName != null) ...[
                          const SizedBox(width: 8),
                          _buildPlanBadge(),
                        ]
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
        const SizedBox(width: 8),
        // Grouped so the row still has two sides to space apart. The balance
        // sits left of the bell: it is something the owner glances at, while
        // the bell is something they act on, and the control they act on stays
        // nearest the thumb.
        Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            WalletCoinPill(salonId: widget.salonId, compact: true),
            const SizedBox(width: 6),
            Container(
          decoration: BoxDecoration(
            color: surfaceColor,
            shape: BoxShape.circle,
            boxShadow: [
              BoxShadow(
                color: Colors.black.withOpacity(0.05),
                blurRadius: 10,
                offset: const Offset(0, 4),
              )
            ]
          ),
          child: Stack(
            clipBehavior: Clip.none,
            children: [
              IconButton(
                icon: Icon(
                  _unreadNotifications > 0
                      ? Icons.notifications_active_outlined
                      : Icons.notifications_none,
                  color: iconColor,
                  size: 26,
                ),
                onPressed: _openNotifications,
              ),
              if (_unreadNotifications > 0)
                Positioned(
                  right: 4,
                  top: 2,
                  child: Container(
                    padding: const EdgeInsets.all(4),
                    decoration: const BoxDecoration(
                      color: Color(0xFFDC2626),
                      shape: BoxShape.circle,
                    ),
                    constraints: const BoxConstraints(
                      minWidth: 18,
                      minHeight: 18,
                    ),
                    alignment: Alignment.center,
                    child: Text(
                      _unreadNotifications > 99 ? '99+' : '$_unreadNotifications',
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 10,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                ),
            ],
          ),
            ),
          ],
        ),
      ],
    );
  }

  Widget _buildPlanBadge() {
    final name = widget.planName ?? 'Starter';
    final isGrowth = name.toLowerCase() == 'growth';

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
      decoration: BoxDecoration(
        color: isGrowth ? Colors.purple.withOpacity(0.1) : Colors.blue.withOpacity(0.1),
        border: Border.all(
          color: isGrowth ? Colors.purple.withOpacity(0.5) : Colors.blue.withOpacity(0.5),
        ),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(
        name.toUpperCase(),
        style: TextStyle(
          fontSize: 9,
          fontWeight: FontWeight.bold,
          color: isGrowth ? Colors.purple : Colors.blue,
        ),
      ),
    );
  }

  Future<void> _openBankDetails() async {
    final saved = await Navigator.push<bool>(
      context,
      MaterialPageRoute(builder: (_) => BankDetailsScreen(salonId: widget.salonId)),
    );
    if (!mounted) return;
    // Hidden only once the server has confirmed the save; the refresh below
    // asks it again either way.
    if (saved == true) setState(() => _bankDetailsMissing = false);
    _fetchHomeData(silent: true);
  }

  Widget _buildBankDetailsWarning() {
    return Container(
      key: const ValueKey('bank_details_warning'),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFFEF2F2), // red-50
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: const Color(0xFFFCA5A5)), // red-300
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Row(
            children: [
              Icon(Icons.account_balance_outlined, color: Color(0xFFDC2626)), // red-600
              SizedBox(width: 8),
              Expanded(
                child: Text(
                  'Bank details not added!',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 16, color: Color(0xFF991B1B)), // red-800
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          const Text(
            'Please add your bank account details to receive payments from BookALook.',
            style: TextStyle(fontSize: 13, color: Color(0xFF991B1B), height: 1.4),
          ),
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: ElevatedButton.icon(
              key: const ValueKey('bank_details_warning_add'),
              onPressed: _openBankDetails,
              icon: const Icon(Icons.add_card, size: 18),
              label: const Text('Add Bank Details', style: TextStyle(fontWeight: FontWeight.bold)),
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFFDC2626),
                foregroundColor: Colors.white,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                elevation: 0,
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildWorkingHoursPrompt() {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFFFF7ED), // orange-50
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: const Color(0xFFFED7AA)), // orange-200
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Icon(Icons.access_time, color: Color(0xFFEA580C)), // orange-600
              const SizedBox(width: 8),
              const Expanded(
                child: Text(
                  'Working Hours Not Set',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 16, color: Color(0xFF9A3412)), // orange-800
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          const Text(
            'Your salon has no working hours configured. Set them now to avoid missing out on bookings.',
            style: TextStyle(fontSize: 13, color: Color(0xFF9A3412), height: 1.4),
          ),
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: ElevatedButton(
              onPressed: () {
                Navigator.push(context, MaterialPageRoute(builder: (_) => SalonTimingsScreen(salonId: widget.salonId)))
                    .then((_) => _fetchHomeData(silent: true));
              },
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFFEA580C),
                foregroundColor: Colors.white,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                elevation: 0,
              ),
              child: const Text('Set Timings'),
            ),
          )
        ],
      ),
    );
  }

  Widget _buildAdminHoursMissingPrompt() {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFFFF7ED), // orange-50
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: const Color(0xFFFED7AA)), // orange-200
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: const [
              Icon(Icons.schedule, color: Color(0xFFEA580C)),
              SizedBox(width: 8),
              Expanded(
                child: Text(
                  'Provider Working Hours Missing',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 16, color: Color(0xFF9A3412)),
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          const Text(
            'Provider mode is enabled, but your personal working schedule is not configured. Customers cannot book you until your schedule is set.',
            style: TextStyle(fontSize: 13, color: Color(0xFF9A3412), height: 1.4),
          ),
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: ElevatedButton(
              onPressed: () {
                AdminProviderConfigSheet.show(
                  context,
                  salonId: widget.salonId,
                  initialStatus: _adminStatus,
                ).then((_) => _fetchHomeData(silent: true));
              },
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFFEA580C),
                foregroundColor: Colors.white,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                elevation: 0,
              ),
              child: const Text('Configure Working Hours'),
            ),
          )
        ],
      ),
    );
  }

  Widget _buildAdminServicesMissingPrompt() {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFFFF7ED), // orange-50
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: const Color(0xFFFED7AA)), // orange-200
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: const [
              Icon(Icons.design_services_outlined, color: Color(0xFFEA580C)),
              SizedBox(width: 8),
              Expanded(
                child: Text(
                  'No Services Assigned',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 16, color: Color(0xFF9A3412)),
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          const Text(
            'You have not selected which salon services you personally perform. Assign services so clients can select you during checkout.',
            style: TextStyle(fontSize: 13, color: Color(0xFF9A3412), height: 1.4),
          ),
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: ElevatedButton(
              onPressed: () {
                AdminProviderConfigSheet.show(
                  context,
                  salonId: widget.salonId,
                  initialStatus: _adminStatus,
                ).then((_) => _fetchHomeData(silent: true));
              },
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFFEA580C),
                foregroundColor: Colors.white,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                elevation: 0,
              ),
              child: const Text('Assign Services'),
            ),
          )
        ],
      ),
    );
  }

  Widget _buildMyAdminTodayCard(bool isDark) {
    final cardBg = isDark ? const Color(0xFF1E293B) : const Color(0xFFF1F5F9);
    final headingColor = isDark ? AppTheme.darkTextHeading : AppTheme.lightTextHeading;
    final subColor = isDark ? AppTheme.darkTextBody : Colors.black54;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
      decoration: BoxDecoration(
        color: cardBg,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(
          color: AppTheme.accentColor.withOpacity(isDark ? 0.3 : 0.2),
        ),
      ),
      child: Row(
        children: [
          Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: AppTheme.accentColor.withOpacity(0.12),
              borderRadius: BorderRadius.circular(12),
            ),
            child: const Icon(Icons.badge_outlined, color: AppTheme.accentColor, size: 22),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'My Appointments Today',
                  style: TextStyle(
                    fontSize: 14,
                    fontWeight: FontWeight.bold,
                    color: headingColor,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  'Assigned to you personally as service provider',
                  style: TextStyle(fontSize: 11, color: subColor),
                ),
              ],
            ),
          ),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
            decoration: BoxDecoration(
              color: AppTheme.accentColor,
              borderRadius: BorderRadius.circular(12),
            ),
            child: Text(
              '$_myAppointmentsToday',
              style: const TextStyle(
                color: Colors.white,
                fontWeight: FontWeight.bold,
                fontSize: 16,
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildScanCard() {
    return InkWell(
      onTap: () => _openScanner(context),
      borderRadius: BorderRadius.circular(16),
      child: Container(
        padding: const EdgeInsets.all(18),
        decoration: BoxDecoration(
          color: AppTheme.accentColor,
          borderRadius: BorderRadius.circular(20),
          boxShadow: [
            BoxShadow(
              color: AppTheme.accentColor.withOpacity(0.3),
              blurRadius: 15,
              offset: const Offset(0, 5),
            )
          ]
        ),
        child: Row(
          children: [
            Container(
              width: 48,
              height: 48,
              decoration: BoxDecoration(
                color: Colors.white.withOpacity(0.2),
                borderRadius: BorderRadius.circular(14),
              ),
              child: const Icon(Icons.qr_code_scanner, color: Colors.white, size: 28),
            ),
            const SizedBox(width: 16),
            const Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('Scan customer QR',
                      style: TextStyle(
                          fontSize: 16, fontWeight: FontWeight.bold, color: Colors.white)),
                  SizedBox(height: 4),
                  Text('Check someone in and start their appointment',
                      style: TextStyle(fontSize: 12, color: Colors.white70, height: 1.3)),
                ],
              ),
            ),
            const Icon(Icons.chevron_right, color: Colors.white70),
          ],
        ),
      ),
    );
  }

  Widget _buildTopStats(bool isDark) {
    // Pastel colors adapted for dark mode
    final apptsBg = isDark ? const Color(0xFF3B285E) : const Color(0xFFF3E8FF);
    final apptsText = isDark ? const Color(0xFFD8B4FE) : const Color(0xFF7C3AED);

    final staffBg = isDark ? const Color(0xFF1E3A5F) : const Color(0xFFE0F2FE);
    final staffText = isDark ? const Color(0xFF7DD3FC) : const Color(0xFF0284C7);

    final leaveBg = isDark ? const Color(0xFF4C1D2F) : const Color(0xFFFFE4E6);
    final leaveText = isDark ? const Color(0xFFFDA4AF) : const Color(0xFFE11D48);

    return Row(
      children: [
        Expanded(child: _buildStatCard("Today's Appts", _todaysAppts.toString(), apptsBg, apptsText, isDark)),
        const SizedBox(width: 12),
        Expanded(child: _buildStatCard("Staff on Duty", _staffOnDuty.toString(), staffBg, staffText, isDark)),
        const SizedBox(width: 12),
        Expanded(child: _buildStatCard("On Leave Today", _onLeaveToday.toString(), leaveBg, leaveText, isDark)),
      ],
    );
  }

  Widget _buildStatCard(String title, String value, Color bgColor, Color textColor, bool isDark) {
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 18, horizontal: 8),
      decoration: BoxDecoration(
        color: bgColor,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        children: [
          Text(title, textAlign: TextAlign.center, style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: isDark ? Colors.white70 : Colors.black54)),
          const SizedBox(height: 8),
          Text(value, style: TextStyle(fontSize: 24, fontWeight: FontWeight.w800, color: textColor)),
        ],
      ),
    );
  }

  Widget _buildBasicAnalytics(bool isDark) {
    final titleColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);
    final cardBg = isDark ? AppTheme.darkSurface : Colors.white;
    final accent = AppTheme.accentColor;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('Performance Overview (30d)', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
        const SizedBox(height: 12),
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: cardBg,
            borderRadius: BorderRadius.circular(16),
            boxShadow: [
              BoxShadow(
                color: Colors.black.withOpacity(isDark ? 0.3 : 0.05),
                blurRadius: 10, offset: const Offset(0, 4)
              )
            ]
          ),
          child: Row(
            mainAxisAlignment: MainAxisAlignment.spaceAround,
            children: [
              _buildAnalyticsMetric('Revenue', '₹${_insights!.overview.revenue.toStringAsFixed(0)}', accent, isDark),
              Container(width: 1, height: 40, color: isDark ? Colors.white24 : Colors.grey[200]),
              _buildAnalyticsMetric('Visits', '${_insights!.overview.totalVisits}', Colors.blue, isDark),
              Container(width: 1, height: 40, color: isDark ? Colors.white24 : Colors.grey[200]),
              _buildAnalyticsMetric('Avg. Bill', '₹${_insights!.overview.averageBill.toStringAsFixed(0)}', Colors.orange, isDark),
            ],
          ),
        )
      ],
    );
  }

  Widget _buildAnalyticsMetric(String label, String value, Color color, bool isDark) {
    return Column(
      children: [
        Text(value, style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: color)),
        const SizedBox(height: 4),
        Text(label, style: TextStyle(fontSize: 12, color: isDark ? Colors.white70 : Colors.black54)),
      ],
    );
  }

  Widget _buildPeakHoursInsights(bool isDark) {
    final titleColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);
    final cardBg = isDark ? AppTheme.darkSurface : Colors.white;
    final accentBg = isDark ? const Color(0xFF3B285E) : const Color(0xFFF5F3FF);
    final accentText = isDark ? const Color(0xFFD8B4FE) : const Color(0xFF7C3AED);
    
    final busiest = _insights!.peakHours!.busiest ?? 'Unknown';
    final quietestDay = _insights!.peakHours!.quietestDay ?? 'Unknown';
    final quietestTime = _insights!.peakHours!.quietest ?? 'Unknown';

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Text('Peak Hour Insights', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
              decoration: BoxDecoration(
                color: Colors.amber.withOpacity(0.2),
                borderRadius: BorderRadius.circular(6),
              ),
              child: const Text('GROWTH PLAN', style: TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: Colors.amber)),
            )
          ],
        ),
        const SizedBox(height: 12),
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: cardBg,
            borderRadius: BorderRadius.circular(16),
            boxShadow: [
              BoxShadow(
                color: Colors.black.withOpacity(isDark ? 0.3 : 0.05),
                blurRadius: 10, offset: const Offset(0, 4)
              )
            ]
          ),
          child: Column(
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(color: accentBg, shape: BoxShape.circle),
                    child: Icon(Icons.insights, color: accentText),
                  ),
                  const SizedBox(width: 16),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('Your Busiest Time', style: TextStyle(fontSize: 13, color: isDark ? Colors.white70 : Colors.black54)),
                        const SizedBox(height: 4),
                        Text(busiest, style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: titleColor)),
                        const SizedBox(height: 12),
                        Text('Your Quietest Time', style: TextStyle(fontSize: 13, color: isDark ? Colors.white70 : Colors.black54)),
                        const SizedBox(height: 4),
                        Text('$quietestDay at $quietestTime', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: titleColor)),
                      ],
                    ),
                  )
                ],
              ),
              const SizedBox(height: 16),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: isDark ? const Color(0xFF1E3A5F) : const Color(0xFFE0F2FE),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Row(
                  children: [
                    const Icon(Icons.lightbulb_outline, color: Color(0xFF0284C7), size: 20),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Text(
                        'Tip: Try creating a discount or happy hour on $quietestDay around $quietestTime to drive more bookings.',
                        style: TextStyle(fontSize: 12, color: isDark ? const Color(0xFF7DD3FC) : const Color(0xFF0284C7)),
                      ),
                    )
                  ],
                ),
              )
            ],
          ),
        )
      ],
    );
  }

  Widget _buildQuickActions(bool isDark) {
    final titleColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);
    final cardBg = isDark ? AppTheme.darkSurface : Colors.white;
    // Add provider uses light purple in demo
    final pBg = isDark ? const Color(0xFF2E2248) : const Color(0xFFF5F3FF);
    final pColor = isDark ? const Color(0xFFA78BFA) : const Color(0xFF8B5CF6);
    
    // Add service uses lighter purple/pink or blue in demo (we use similar to provider)
    final sBg = isDark ? const Color(0xFF2E2248) : const Color(0xFFF5F3FF);
    final sColor = isDark ? const Color(0xFFA78BFA) : const Color(0xFF8B5CF6);

    // Mark closed uses orange
    final cBg = isDark ? const Color(0xFF422E1A) : const Color(0xFFFFFBEB);
    final cColor = isDark ? const Color(0xFFFBBF24) : const Color(0xFFD97706);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('Quick Actions', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
        const SizedBox(height: 16),
        Row(
          children: [
            Expanded(
              child: _buildActionBtn("Add Provider", Icons.person_add_alt_1, pBg, pColor, () {
                Navigator.push(context, MaterialPageRoute(builder: (_) => AddStaffScreen(salonId: widget.salonId))).then((_) => _fetchHomeData(silent: true));
              }),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: _buildActionBtn("Add Service", Icons.add_circle_outline, sBg, sColor, () {
                Navigator.push(context, MaterialPageRoute(builder: (_) => AddServiceFlow(salonId: widget.salonId)));
              }),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: _buildActionBtn("Mark Closed", Icons.calendar_today, cBg, cColor, () async {
                final now = DateTime.now();
                final closed = await CloseDaySheet.show(context, salonId: widget.salonId, initialDate: now);
                if (closed == true) _fetchHomeData(silent: true);
              }),
            ),
          ],
        )
      ],
    );
  }

  Widget _buildActionBtn(String title, IconData icon, Color bgColor, Color iconColor, VoidCallback onTap) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(16),
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 20, horizontal: 8),
        decoration: BoxDecoration(
          color: bgColor,
          borderRadius: BorderRadius.circular(16),
        ),
        child: Column(
          children: [
            Icon(icon, color: iconColor, size: 28),
            const SizedBox(height: 12),
            Text(title, textAlign: TextAlign.center, style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: iconColor)),
          ],
        ),
      ),
    );
  }

  Widget _buildPendingLeavesOrClosure(bool isDark) {
    final titleColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);

    if (_isClosedToday) {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('Today\'s Status', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
          const SizedBox(height: 16),
          Container(
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: isDark ? const Color(0xFF4C1D2F) : const Color(0xFFFEF2F2),
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: isDark ? const Color(0xFF9F1239) : const Color(0xFFFECACA)),
            ),
            child: Row(
              children: [
                Icon(Icons.info_outline, color: isDark ? const Color(0xFFFDA4AF) : const Color(0xFFDC2626)),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Salon is Marked Closed Today', style: TextStyle(fontWeight: FontWeight.bold, color: isDark ? const Color(0xFFFDA4AF) : const Color(0xFF991B1B))),
                      if (_closureReason != null && _closureReason!.isNotEmpty)
                        Text('Reason: $_closureReason', style: TextStyle(fontSize: 12, color: isDark ? const Color(0xFFFECDD3) : const Color(0xFF991B1B))),
                    ],
                  ),
                )
              ],
            ),
          )
        ],
      );
    }

    if (_pendingLeaves.isEmpty) return const SizedBox.shrink();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Text('Pending Leave Requests', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
            Text('${_pendingLeaves.length}', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: AppTheme.accentColor)),
          ],
        ),
        const SizedBox(height: 16),
        ..._pendingLeaves.map((leave) {
          final providerName = leave.provider?['name'] ?? 'Unknown Provider';
          String timeFmt = '';
          if (leave.isFullDay) {
            timeFmt = '${DateFormat('dd MMM yyyy').format(DateTime.parse(leave.leaveDate))} • Full Day';
          } else {
            timeFmt = '${DateFormat('dd MMM yyyy').format(DateTime.parse(leave.leaveDate))} • ${leave.startTime} - ${leave.endTime}';
          }

          return Container(
            margin: const EdgeInsets.only(bottom: 12),
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: isDark ? AppTheme.darkSurface : Colors.white,
              borderRadius: BorderRadius.circular(16),
              boxShadow: [
                BoxShadow(
                  color: Colors.black.withOpacity(isDark ? 0.2 : 0.04),
                  blurRadius: 10,
                  offset: const Offset(0, 4),
                )
              ]
            ),
            child: Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(providerName, style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: titleColor)),
                      const SizedBox(height: 4),
                      Text(timeFmt, style: TextStyle(fontSize: 12, color: isDark ? Colors.white70 : Colors.black54)),
                      if (leave.reason != null && leave.reason!.isNotEmpty)
                        Text(leave.reason!, style: TextStyle(fontSize: 12, color: isDark ? Colors.white54 : Colors.black38)),
                    ],
                  ),
                ),
                ElevatedButton(
                  onPressed: () => _decideLeave(leave, 'approved'),
                  style: ElevatedButton.styleFrom(
                    backgroundColor: const Color(0xFF10B981),
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 0),
                    minimumSize: const Size(0, 32),
                    elevation: 0,
                  ),
                  child: const Text('Approve', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                ),
                const SizedBox(width: 8),
                ElevatedButton(
                  onPressed: () => _decideLeave(leave, 'rejected'),
                  style: ElevatedButton.styleFrom(
                    backgroundColor: const Color(0xFFEF4444),
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 0),
                    minimumSize: const Size(0, 32),
                    elevation: 0,
                  ),
                  child: const Text('Reject', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                ),
              ],
            ),
          );
        }),
      ],
    );
  }

  Widget _buildProviderLoad(bool isDark) {
    if (_staff.isEmpty) return const SizedBox.shrink();
    
    final titleColor = isDark ? AppTheme.darkTextHeading : const Color(0xFF1A1A1A);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text("Today's Provider Load", style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: titleColor)),
        const SizedBox(height: 16),
        GridView.builder(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
            crossAxisCount: 2,
            crossAxisSpacing: 12,
            mainAxisSpacing: 12,
            childAspectRatio: 2.3,
          ),
          itemCount: _staff.where((s) => s.isActive).length,
          itemBuilder: (context, index) {
            final activeStaff = _staff.where((s) => s.isActive).toList();
            final member = activeStaff[index];
            final load = _providerLoads[member.id] ?? 0;

            return Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
              decoration: BoxDecoration(
                color: isDark ? AppTheme.darkSurface : Colors.white,
                borderRadius: BorderRadius.circular(16),
                boxShadow: [
                  BoxShadow(
                    color: Colors.black.withOpacity(isDark ? 0.2 : 0.04),
                    blurRadius: 10,
                    offset: const Offset(0, 4),
                  )
                ]
              ),
              child: Row(
                children: [
                  InitialsAvatar(
                    name: member.user?['name'] ?? 'Unknown',
                    radius: 20,
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Text(member.user?['name'] ?? 'Unknown', maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: titleColor)),
                        if (member.specialization != null)
                          Text(member.specialization!, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 10, color: isDark ? Colors.white60 : Colors.black45)),
                      ],
                    ),
                  ),
                  Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text('$load', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: AppTheme.accentColor)),
                      Text('appts', style: TextStyle(fontSize: 9, color: isDark ? Colors.white54 : Colors.black45, fontWeight: FontWeight.w600)),
                    ],
                  )
                ],
              ),
            );
          },
        )
      ],
    );
  }
}
