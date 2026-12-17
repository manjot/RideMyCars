import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../core/constants/app_colors.dart';
import '../../providers/auth_provider.dart';
import '../../providers/country_provider.dart';
import '../../providers/driver_provider.dart';
import '../../providers/notification_provider.dart';
import '../account/manage_account_screen.dart';
import '../account/verification_documents_screen.dart';
import '../auth/driver_login_screen.dart';
import '../earnings/driver_earnings_screen.dart';
import '../earnings/incentives_screen.dart';
import '../notifications/notifications_screen.dart';
import '../support/help_support_screen.dart';
import '../referral/driver_referral_screen.dart';
import '../safety/sos_contacts_screen.dart';
import '../safety/widgets/sos_floating_button.dart';
import '../trip/active_trip_screen.dart';
import '../trips/driver_trips_screen.dart';
import '../../core/services/sound_service.dart';
import 'incoming_job_dialog.dart';

class DriverDashboardScreen extends StatefulWidget {
  const DriverDashboardScreen({super.key});

  @override
  State<DriverDashboardScreen> createState() => _DriverDashboardScreenState();
}

class _DriverDashboardScreenState extends State<DriverDashboardScreen> {
  bool _dialogOpen = false;
  final Set<String> _handledJobKeys = {};

  Future<void> _callPhone(String? phone) async {
    if (phone == null || phone.isEmpty) return;
    final uri = Uri.parse('tel:$phone');
    if (await canLaunchUrl(uri)) {
      await launchUrl(uri);
    }
  }

  Future<void> _handleToggleOnline(DriverProvider driver) async {
    final success = await driver.toggleOnline();
    if (!mounted) return;
    if (!success && driver.errorMessage != null && driver.errorMessage!.isNotEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Row(
            children: [
              const Icon(Icons.info_outline_rounded, color: Colors.white, size: 20),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  driver.errorMessage!,
                  style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
                ),
              ),
            ],
          ),
          backgroundColor: AppColors.danger,
          behavior: SnackBarBehavior.floating,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
          duration: const Duration(seconds: 4),
          action: SnackBarAction(
            label: 'OK',
            textColor: Colors.white,
            onPressed: () => ScaffoldMessenger.of(context).hideCurrentSnackBar(),
          ),
        ),
      );
    }
  }

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final country = Provider.of<CountryProvider>(context, listen: false);
      country.autoDetectCountry();
      final driver = Provider.of<DriverProvider>(context, listen: false);
      driver.init();
      Provider.of<NotificationProvider>(context, listen: false).startPolling();
    });
  }

  void _openJobDialog(Map<String, dynamic> job, DriverProvider driver) {
    if (_dialogOpen || driver.isIncomingDialogOpen) return;

    final assignmentId = int.tryParse((job['assignment_id'] ?? job['id'] ?? '').toString());
    final rideId = int.tryParse((job['ride_id'] ?? job['ride']?['id'] ?? '').toString());
    final deliveryId = int.tryParse((job['package_delivery_id'] ?? job['delivery_id'] ?? '').toString());
    final bookingId = int.tryParse((job['driver_booking_id'] ?? job['booking_id'] ?? '').toString());
    final isBackup = job['is_backup'] == true || job['assignment_type'] == 'backup';

    final jobKey = '${assignmentId ?? 0}_${rideId ?? 0}_${deliveryId ?? 0}_${bookingId ?? 0}';
    if (_handledJobKeys.contains(jobKey)) return;

    // Requirement 5: Upgraded Chauffeurs in Chauffeur mode receive ONLY Driver Hire requests!
    if (driver.isChauffeur && driver.activeChauffeurOnline && bookingId == null) {
      return;
    }
    if (driver.isChauffeur && !driver.activeChauffeurOnline && bookingId != null) {
      return;
    }

    _dialogOpen = true;
    driver.setIncomingDialogOpen(true);

    showDialog(
      context: context,
      barrierDismissible: false,
      builder: (dialogCtx) => IncomingJobDialog(
        request: job,
        onAccept: () async {
          _handledJobKeys.add(jobKey);
          SoundService.instance.stopRingtone();
          bool ok = false;
          try {
            ok = await driver.respondToRequest(
              assignmentId,
              'accept',
              rideId: rideId,
              deliveryId: deliveryId,
              bookingId: bookingId,
              jobData: job,
            );
          } catch (e) {
            debugPrint('Error responding to assignment: $e');
          } finally {
            if (dialogCtx.mounted) {
              Navigator.of(dialogCtx, rootNavigator: true).pop();
            }
            _dialogOpen = false;
            driver.setIncomingDialogOpen(false);
          }

          if (!mounted) return;

          if (ok) {
            if (isBackup || driver.lastAssignmentResponse?['reserved'] == true) {
              ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(
                  content: Text('✓ Reserved as Backup Chauffeur! Awaiting customer confirmation.'),
                  backgroundColor: Colors.amber,
                  duration: Duration(seconds: 5),
                ),
              );
            } else {
              final isQueued = driver.lastAssignmentResponse?['is_queued'] == true ||
                  driver.activeRides.length > 1;

              if (isQueued) {
                ScaffoldMessenger.of(context).showSnackBar(
                  const SnackBar(
                    content: Text('✓ Additional Ride Accepted! Queued as your next trip after current dropoff.'),
                    backgroundColor: AppColors.success,
                    duration: Duration(seconds: 4),
                  ),
                );
              } else {
                final acceptedRide = driver.lastAcceptedRide ??
                    driver.lastAssignmentResponse?['ride'] ??
                    driver.lastAssignmentResponse?['delivery'] ??
                    (driver.activeRides.isNotEmpty ? driver.activeRides.first : job);

                Navigator.push(
                  context,
                  MaterialPageRoute(
                    builder: (_) => ActiveTripScreen(ride: Map<String, dynamic>.from(acceptedRide)),
                  ),
                );

                ScaffoldMessenger.of(context).showSnackBar(
                  const SnackBar(
                    content: Text('✓ Ride Accepted! Opening navigation.'),
                    backgroundColor: AppColors.success,
                    duration: Duration(seconds: 3),
                  ),
                );
              }
            }
          } else {
            ScaffoldMessenger.of(context).showSnackBar(
              SnackBar(
                content: Text(driver.errorMessage ?? 'Could not accept ride. It may have expired or been assigned.'),
                backgroundColor: AppColors.danger,
              ),
            );
          }
        },
        onDecline: () async {
          _handledJobKeys.add(jobKey);
          SoundService.instance.stopRingtone();
          driver.removePendingRequestLocally(
            assignmentId: assignmentId,
            rideId: rideId,
            deliveryId: deliveryId,
            bookingId: bookingId,
          );

          if (dialogCtx.mounted) {
            Navigator.of(dialogCtx, rootNavigator: true).pop();
          }
          _dialogOpen = false;
          driver.setIncomingDialogOpen(false);

          await driver.respondToRequest(
            assignmentId,
            'reject',
            rideId: rideId,
            deliveryId: deliveryId,
            bookingId: bookingId,
          );
          if (mounted) {
            ScaffoldMessenger.of(context).showSnackBar(
              const SnackBar(
                content: Text('Job declined.'),
                duration: Duration(seconds: 2),
              ),
            );
          }
        },
      ),
    ).then((_) {
      _dialogOpen = false;
      driver.setIncomingDialogOpen(false);
    });
  }

  void _checkIncomingJobs(DriverProvider driver) {
    if (!mounted) return;
    final isCurrentRoute = ModalRoute.of(context)?.isCurrent == true;
    if (isCurrentRoute && driver.lastRiderCancellation != null) {
      final reason = driver.lastRiderCancellation?['reason']?.toString() ?? 'Ride request was cancelled by the rider.';
      driver.clearRiderCancellation();
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(
          content: Text(reason),
          backgroundColor: AppColors.danger,
          behavior: SnackBarBehavior.floating,
          duration: const Duration(seconds: 4),
        ),
      );
    }
    if (!isCurrentRoute || _dialogOpen || driver.isIncomingDialogOpen) return;
    final unhandled = driver.pendingRequests.where((j) {
      final rem = j['remaining_seconds'];
      if (rem != null && (int.tryParse(rem.toString()) ?? 1) <= 0) return false;
      final exp = j['expires_at'];
      if (exp != null) {
        try {
          if (DateTime.parse(exp.toString()).toLocal().isBefore(DateTime.now())) return false;
        } catch (_) {}
      }
      final aId = int.tryParse((j['assignment_id'] ?? j['id'] ?? '').toString());
      final rId = int.tryParse((j['ride_id'] ?? '').toString());
      final dId = int.tryParse((j['package_delivery_id'] ?? j['delivery_id'] ?? '').toString());
      final bId = int.tryParse((j['driver_booking_id'] ?? j['booking_id'] ?? '').toString());
      final key = '${aId ?? 0}_${rId ?? 0}_${dId ?? 0}_${bId ?? 0}';
      return !_handledJobKeys.contains(key);
    }).toList();

    if (unhandled.isNotEmpty) {
      _openJobDialog(unhandled.first, driver);
    }
  }

  void _showCountrySelector(CountryProvider countryProv) {
    showModalBottomSheet(
      context: context,
      backgroundColor: const Color(0xFF0F172A),
      isScrollControlled: true,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => SafeArea(
        top: false,
        bottom: true,
        child: Padding(
          padding: EdgeInsets.only(bottom: MediaQuery.of(ctx).padding.bottom),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const SizedBox(height: 12),
              Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(
                  color: Colors.white24,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 16, 20, 10),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    const Text(
                      'Select Currency & Country',
                      style: TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.bold),
                    ),
                    IconButton(
                      icon: const Icon(Icons.close, color: Colors.white60, size: 20),
                      onPressed: () => Navigator.pop(ctx),
                    ),
                  ],
                ),
              ),
              Flexible(
                child: ListView.builder(
                  shrinkWrap: true,
                  itemCount: CountryProvider.supportedCountries.length,
                  itemBuilder: (_, idx) {
                    final item = CountryProvider.supportedCountries[idx];
                    final isSelected = item.code == countryProv.selectedCountryCode;
                    return ListTile(
                      leading: Text(item.flag, style: const TextStyle(fontSize: 24)),
                      title: Text(item.name, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13.5)),
                      subtitle: Text('${item.currency} (${item.symbol})', style: const TextStyle(color: Colors.white60, fontSize: 12)),
                      trailing: isSelected
                          ? const Icon(Icons.check_circle_rounded, color: Color(0xFF3B82F6), size: 22)
                          : null,
                      onTap: () async {
                        final code = item.code;
                        Navigator.pop(ctx);
                        final driver = Provider.of<DriverProvider>(context, listen: false);
                        await countryProv.setCountry(code);
                        await driver.fetchEarnings();
                        await driver.fetchActiveRides();
                        await driver.pollPendingRequests();
                      },
                    );
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final auth = Provider.of<AuthProvider>(context);
    final driver = Provider.of<DriverProvider>(context);
    final notifs = Provider.of<NotificationProvider>(context);
    final countryProv = Provider.of<CountryProvider>(context);

    // Watch for incoming jobs
    WidgetsBinding.instance.addPostFrameCallback((_) => _checkIncomingJobs(driver));

    return Scaffold(
      backgroundColor: AppColors.backgroundDark,
      resizeToAvoidBottomInset: true,
      drawer: _buildDrawer(context, auth),
      floatingActionButton: Builder(
        builder: (ctx) {
          final activeRide = driver.activeRides.isNotEmpty ? driver.activeRides.first : null;
          final custPhone = activeRide?['customer_phone'] ??
              activeRide?['rider']?['phone'] ??
              activeRide?['rider_phone'] ??
              activeRide?['passenger_phone'];
          final custName = activeRide?['customer_name'] ??
              activeRide?['rider']?['name'] ??
              activeRide?['rider_name'] ??
              activeRide?['passenger_name'] ??
              'Passenger';
          final rideId = activeRide?['id'] as int?;

          return SosFloatingButton(
            role: 'driver',
            rideId: rideId,
            assignedPhone: custPhone?.toString(),
            assignedName: custName.toString(),
          );
        },
      ),
      appBar: AppBar(
        backgroundColor: AppColors.surfaceDark,
        elevation: 0,
        titleSpacing: 10,
        title: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 32,
              height: 32,
              decoration: BoxDecoration(
                color: AppColors.primary,
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Icon(Icons.local_taxi_rounded, color: AppColors.backgroundDark, size: 20),
            ),
            const SizedBox(width: 8),
            const Flexible(
              child: Text(
                'Driver Console',
                style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w900, fontSize: 16.5),
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ],
        ),
        actions: [
          // Country & Currency Selector Pill (Matches Rider App UI: 🇮🇳 IND ₹ ▾)
          GestureDetector(
            onTap: () => _showCountrySelector(countryProv),
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
              margin: const EdgeInsets.symmetric(vertical: 9),
              decoration: BoxDecoration(
                color: AppColors.surfaceDark,
                borderRadius: BorderRadius.circular(20),
                border: Border.all(color: AppColors.primary.withOpacity(0.5)),
                boxShadow: [
                  BoxShadow(
                    color: Colors.black.withOpacity(0.35),
                    blurRadius: 10,
                    offset: const Offset(0, 4),
                  ),
                ],
              ),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    '${countryProv.flag} ${countryProv.selectedCountryCode} ${countryProv.currencySymbol}',
                    style: const TextStyle(color: Colors.white, fontSize: 11.5, fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(width: 2),
                  const Icon(Icons.arrow_drop_down_rounded, color: AppColors.primary, size: 18),
                ],
              ),
            ),
          ),
          const SizedBox(width: 4),
          // Notification Bell with Badge
          Stack(
            alignment: Alignment.center,
            children: [
              IconButton(
                icon: const Icon(Icons.notifications_none_rounded, color: AppColors.textLight),
                onPressed: () {
                  Navigator.push(
                    context,
                    MaterialPageRoute(builder: (_) => const NotificationsScreen()),
                  );
                },
              ),
              if (notifs.unreadCount > 0)
                Positioned(
                  top: 10,
                  right: 10,
                  child: Container(
                    padding: const EdgeInsets.all(4),
                    decoration: const BoxDecoration(
                      color: AppColors.danger,
                      shape: BoxShape.circle,
                    ),
                    constraints: const BoxConstraints(minWidth: 16, minHeight: 16),
                    child: Text(
                      '${notifs.unreadCount}',
                      textAlign: TextAlign.center,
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
          // Driver Avatar in top corner
          Builder(
            builder: (btnCtx) => GestureDetector(
              onTap: () => Scaffold.of(btnCtx).openDrawer(),
              child: Container(
                margin: const EdgeInsets.only(right: 12),
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(color: AppColors.primary, width: 2),
                ),
                child: CircleAvatar(
                  radius: 17,
                  backgroundColor: AppColors.primary,
                  backgroundImage: (auth.avatarUrl != null && auth.avatarUrl!.isNotEmpty)
                      ? NetworkImage(auth.avatarUrl!)
                      : null,
                  child: (auth.avatarUrl == null || auth.avatarUrl!.isEmpty)
                      ? Text(
                          (auth.userName ?? 'D').trim().isNotEmpty
                              ? (auth.userName ?? 'D').trim()[0].toUpperCase()
                              : 'D',
                          style: const TextStyle(
                            color: AppColors.backgroundDark,
                            fontWeight: FontWeight.bold,
                            fontSize: 14,
                          ),
                        )
                      : null,
                ),
              ),
            ),
          ),
        ],
      ),
      body: RefreshIndicator(
        color: AppColors.primary,
        onRefresh: () async {
          await driver.refreshDashboard();
        },
        child: SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(20.0),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              // Sticky High-Visibility Banner for Incoming Jobs (always visible when ringtone/order arrives)
              _buildIncomingJobStickyBanner(driver),

              // Requirement 5: Active Chauffeur Switch for upgraded Chauffeurs
              if (driver.isChauffeur) ...[
                _buildChauffeurSwitchCard(driver),
                const SizedBox(height: 14),
              ],

              // Online / Offline Toggle Banner
              _buildOnlineStatusCard(driver),
              const SizedBox(height: 10),

              // Assigned Vehicle Category Pill (taps to Vehicle Verification)
              InkWell(
                onTap: () => Navigator.push(
                  context,
                  MaterialPageRoute(builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 0)),
                ),
                borderRadius: BorderRadius.circular(14),
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                  decoration: BoxDecoration(
                    color: AppColors.surfaceDark,
                    borderRadius: BorderRadius.circular(14),
                    border: Border.all(
                      color: driver.approvedVehicleCategory != null
                          ? AppColors.success.withOpacity(0.4)
                          : AppColors.primary.withOpacity(0.35),
                    ),
                  ),
                  child: Row(
                    children: [
                      Icon(
                        Icons.directions_car_filled_rounded,
                        color: driver.approvedVehicleCategory != null ? AppColors.success : AppColors.primary,
                        size: 18,
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Text(
                          'Dispatch Category: ${driver.vehicleCategoryLabel}',
                          style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w700, fontSize: 12.5),
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                        decoration: BoxDecoration(
                          color: (driver.approvedVehicleCategory != null ? AppColors.success : AppColors.warning)
                              .withOpacity(0.16),
                          borderRadius: BorderRadius.circular(8),
                        ),
                        child: Text(
                          driver.approvedVehicleCategory != null ? 'APPROVED' : 'VERIFY',
                          style: TextStyle(
                            color: driver.approvedVehicleCategory != null ? AppColors.success : AppColors.warning,
                            fontSize: 10,
                            fontWeight: FontWeight.w900,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 14),

              // Incentive Quick Banner
              _buildIncentiveQuickBanner(context),
              const SizedBox(height: 12),

              // Document Verification Quick Banner
              _buildVerificationQuickBanner(context),
              const SizedBox(height: 18),

              // Active Rides Section (PRIORITY #1 AT TOP OF CONSOLE)
              if (driver.activeRides.isNotEmpty) ...[
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(
                      child: Row(
                        children: [
                          Container(
                            width: 10,
                            height: 10,
                            decoration: const BoxDecoration(
                              color: AppColors.success,
                              shape: BoxShape.circle,
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(
                              'Active Trip (${driver.activeRides.length})',
                              style: const TextStyle(
                                color: AppColors.textLight,
                                fontSize: 17,
                                fontWeight: FontWeight.w800,
                              ),
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.refresh_rounded, color: AppColors.success, size: 20),
                      onPressed: () => driver.fetchActiveRides(),
                      tooltip: 'Refresh Active Trips',
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                ...driver.activeRides.map((r) => _buildActiveRideCard(context, r, driver)),
                const SizedBox(height: 20),
              ],

              // Pending Payment & Booking Verification Requests (Parity with Web Dashboard!)
              if (driver.pendingVerifications.isNotEmpty) ...[
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(
                      child: Row(
                        children: [
                          Container(
                            width: 10,
                            height: 10,
                            decoration: const BoxDecoration(
                              color: Colors.amber,
                              shape: BoxShape.circle,
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(
                              'Pending Verifications (${driver.pendingVerifications.length})',
                              style: const TextStyle(
                                color: AppColors.textLight,
                                fontSize: 17,
                                fontWeight: FontWeight.w800,
                              ),
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.refresh_rounded, color: Colors.amber, size: 20),
                      onPressed: () => driver.pollPendingRequests(),
                      tooltip: 'Refresh Verifications',
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                ...driver.pendingVerifications.map((item) => _buildPendingVerificationCard(context, item, driver)),
                const SizedBox(height: 20),
              ],

              // Available Ride Requests Section (Like Web Version!)
              if (driver.pendingRequests.isNotEmpty) ...[
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(
                      child: Row(
                        children: [
                          Container(
                            width: 10,
                            height: 10,
                            decoration: const BoxDecoration(
                              color: AppColors.primary,
                              shape: BoxShape.circle,
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(
                              'Available Jobs (${driver.pendingRequests.length})',
                              style: const TextStyle(
                                color: AppColors.textLight,
                                fontSize: 17,
                                fontWeight: FontWeight.w800,
                              ),
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    const Text(
                      'Live Dispatch',
                      style: TextStyle(
                        color: AppColors.primary,
                        fontSize: 12,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 12),
                ...driver.pendingRequests.map((job) => _buildAvailableJobCard(context, job, driver)),
                const SizedBox(height: 20),
              ] else if (driver.isOnline && driver.pendingVerifications.isEmpty && driver.activeRides.isEmpty) ...[
                Container(
                  margin: const EdgeInsets.only(bottom: 24),
                  padding: const EdgeInsets.all(16),
                  decoration: BoxDecoration(
                    color: AppColors.surfaceDark,
                    borderRadius: BorderRadius.circular(18),
                    border: Border.all(color: Colors.white10),
                  ),
                  child: Row(
                    children: [
                      Container(
                        padding: const EdgeInsets.all(10),
                        decoration: BoxDecoration(
                          color: AppColors.primary.withOpacity(0.15),
                          shape: BoxShape.circle,
                        ),
                        child: const Icon(Icons.radar_rounded, color: AppColors.primary, size: 22),
                      ),
                      const SizedBox(width: 14),
                      const Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'Scanning for nearby ride requests...',
                              style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 14),
                            ),
                            SizedBox(height: 2),
                            Text(
                              'New rider jobs will pop up here in real time.',
                              style: TextStyle(color: AppColors.textMuted, fontSize: 12),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              ],

              // Earnings Overview
              const Text(
                'Earnings Summary',
                style: TextStyle(
                  color: AppColors.textLight,
                  fontSize: 18,
                  fontWeight: FontWeight.w800,
                ),
              ),
              const SizedBox(height: 14),
              Row(
                children: [
                  Expanded(
                    child: _buildEarningTile('TODAY', '${countryProv.currencySymbol}${(driver.earnings['today'] as num?)?.toStringAsFixed(0) ?? "0"}', AppColors.success),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: _buildEarningTile('THIS WEEK', '${countryProv.currencySymbol}${(driver.earnings['week'] as num?)?.toStringAsFixed(0) ?? "0"}', AppColors.info),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              Row(
                children: [
                  Expanded(
                    child: _buildEarningTile('THIS MONTH', '${countryProv.currencySymbol}${(driver.earnings['month'] as num?)?.toStringAsFixed(0) ?? "0"}', AppColors.purple),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: _buildEarningTile('TOTAL TRIPS', '${driver.earnings['total_trips'] ?? 0}', AppColors.primary),
                  ),
                ],
              ),
              const SizedBox(height: 28),

              // Driver Profile Card
              Card(
                color: AppColors.surfaceDark,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                child: Padding(
                  padding: const EdgeInsets.all(18),
                  child: Row(
                    children: [
                      Container(
                        width: 48,
                        height: 48,
                        decoration: BoxDecoration(
                          shape: BoxShape.circle,
                          border: Border.all(color: AppColors.primary, width: 2),
                        ),
                        child: ClipOval(
                          child: (auth.avatarUrl != null && auth.avatarUrl!.isNotEmpty)
                              ? Image.network(
                                  auth.avatarUrl!,
                                  fit: BoxFit.cover,
                                  errorBuilder: (_, __, ___) => Container(
                                    color: AppColors.primary,
                                    alignment: Alignment.center,
                                    child: Text(
                                      (auth.userName ?? 'D').trim().isNotEmpty ? (auth.userName ?? 'D').trim()[0].toUpperCase() : 'D',
                                      style: const TextStyle(color: AppColors.backgroundDark, fontWeight: FontWeight.bold, fontSize: 18),
                                    ),
                                  ),
                                )
                              : Container(
                                  color: AppColors.primary,
                                  alignment: Alignment.center,
                                  child: Text(
                                    (auth.userName ?? 'D').trim().isNotEmpty ? (auth.userName ?? 'D').trim()[0].toUpperCase() : 'D',
                                    style: const TextStyle(color: AppColors.backgroundDark, fontWeight: FontWeight.bold, fontSize: 18),
                                  ),
                                ),
                        ),
                      ),
                      const SizedBox(width: 14),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              auth.userName ?? 'Driver Partner',
                              style: const TextStyle(
                                color: AppColors.textLight,
                                fontWeight: FontWeight.bold,
                                fontSize: 16,
                              ),
                            ),
                            Row(
                              children: [
                                if (driver.isDriverDocsVerified) ...[
                                  Icon(
                                    Icons.verified_rounded,
                                    size: 14,
                                    color: (driver.isChauffeur && driver.isGuarantorVerified)
                                        ? AppColors.purple
                                        : AppColors.success,
                                  ),
                                  const SizedBox(width: 4),
                                ],
                                Flexible(
                                  child: Text(
                                    driver.professionalBadgeLabel,
                                    style: TextStyle(
                                      color: driver.isDriverDocsVerified
                                          ? ((driver.isChauffeur && driver.isGuarantorVerified)
                                              ? const Color(0xFFD8B4FE)
                                              : AppColors.success)
                                          : AppColors.warning,
                                      fontSize: 12,
                                      fontWeight: FontWeight.w600,
                                    ),
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildIncomingJobStickyBanner(DriverProvider driver) {
    if (driver.pendingRequests.isEmpty) {
      return const SizedBox.shrink();
    }

    final hasRequests = driver.pendingRequests.isNotEmpty;
    final firstJob = hasRequests ? driver.pendingRequests.first : null;
    final rawFare = firstJob?['fare'] ?? firstJob?['total_price'] ?? 0.0;
    final fare = double.tryParse(rawFare.toString()) ?? 0.0;
    final countryProv = Provider.of<CountryProvider>(context, listen: false);
    final bannerCurrSym = (firstJob?['currency_symbol'] ?? countryProv.currencySymbol).toString();
    final pickup = (firstJob?['pickup_location'] ?? 'Pickup available').toString();
    final count = driver.pendingRequests.length;
    final bannerTitle = count == 1 ? '1 INCOMING ORDER' : '$count INCOMING ORDERS';

    return Container(
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          colors: [Color(0xFF991B1B), Color(0xFFDC2626)],
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
        ),
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: Colors.amberAccent, width: 2),
        boxShadow: [
          BoxShadow(
            color: Colors.red.withOpacity(0.4),
            blurRadius: 20,
            offset: const Offset(0, 6),
          ),
        ],
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          borderRadius: BorderRadius.circular(22),
          onTap: () {
            if (hasRequests && firstJob != null) {
              _openJobDialog(firstJob, driver);
            }
          },
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
            child: Row(
              children: [
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: const BoxDecoration(
                    color: Colors.white,
                    shape: BoxShape.circle,
                  ),
                  child: const Icon(Icons.campaign_rounded, color: Colors.red, size: 24),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                            decoration: BoxDecoration(
                              color: Colors.white24,
                              borderRadius: BorderRadius.circular(6),
                            ),
                            child: Text(
                              bannerTitle,
                              style: const TextStyle(
                                color: Colors.white,
                                fontSize: 10,
                                fontWeight: FontWeight.w900,
                                letterSpacing: 0.5,
                              ),
                            ),
                          ),
                          if (fare > 0) ...[
                            const SizedBox(width: 6),
                            Flexible(
                              child: Text(
                                '+$bannerCurrSym${fare.toStringAsFixed(0)}',
                                style: const TextStyle(
                                  color: Color(0xFFFDE047),
                                  fontWeight: FontWeight.w900,
                                  fontSize: 14,
                                ),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                          ],
                          Builder(builder: (_) {
                            final bRem = firstJob?['remaining_seconds'];
                            final bExp = firstJob?['expires_at'];
                            int bSecs = 0;
                            if (bRem != null) {
                              bSecs = int.tryParse(bRem.toString()) ?? 0;
                            } else if (bExp != null) {
                              try {
                                final d = DateTime.parse(bExp.toString()).toLocal().difference(DateTime.now()).inSeconds;
                                bSecs = d > 0 ? d : 0;
                              } catch (_) {}
                            }
                            if (bSecs <= 0) return const SizedBox.shrink();
                            return Padding(
                              padding: const EdgeInsets.only(left: 6),
                              child: Container(
                                padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                                decoration: BoxDecoration(
                                  color: bSecs <= 30 ? Colors.black45 : Colors.amber.withOpacity(0.25),
                                  borderRadius: BorderRadius.circular(6),
                                  border: Border.all(color: Colors.amberAccent, width: 0.8),
                                ),
                                child: Text(
                                  '⏱️ ${(bSecs ~/ 60).toString().padLeft(2, '0')}:${(bSecs % 60).toString().padLeft(2, '0')}',
                                  style: const TextStyle(
                                    color: Colors.white,
                                    fontSize: 10,
                                    fontWeight: FontWeight.w900,
                                    fontFamily: 'monospace',
                                  ),
                                ),
                              ),
                            );
                          }),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        'Pickup: $pickup',
                        style: const TextStyle(
                          color: Colors.white,
                          fontWeight: FontWeight.w700,
                          fontSize: 12,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 8),
                ElevatedButton(
                  onPressed: () {
                    if (hasRequests && firstJob != null) {
                      _openJobDialog(firstJob, driver);
                    }
                  },
                  style: ElevatedButton.styleFrom(
                    backgroundColor: Colors.white,
                    foregroundColor: Colors.red.shade900,
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    elevation: 4,
                  ),
                  child: const Text('VIEW', style: TextStyle(fontWeight: FontWeight.w900, fontSize: 12)),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Future<void> _promptStartRidePin(BuildContext context, int rideId, DriverProvider driver, {String type = 'ride'}) async {
    final TextEditingController pinCtrl = TextEditingController();
    String? localError;
    bool isSubmitting = false;

    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (ctx) => StatefulBuilder(
        builder: (modalCtx, setModalState) {
          final isDark = Theme.of(modalCtx).brightness == Brightness.dark;
          return Padding(
            padding: EdgeInsets.only(
              bottom: MediaQuery.of(modalCtx).viewInsets.bottom,
            ),
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 24),
              decoration: BoxDecoration(
                color: isDark ? const Color(0xFF0F172A) : Colors.white,
                borderRadius: const BorderRadius.vertical(top: Radius.circular(28)),
                boxShadow: [
                  BoxShadow(
                    color: Colors.black.withOpacity(0.35),
                    blurRadius: 20,
                    offset: const Offset(0, -5),
                  ),
                ],
              ),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Center(
                    child: Container(
                      width: 44,
                      height: 5,
                      decoration: BoxDecoration(
                        color: Colors.grey.withOpacity(0.4),
                        borderRadius: BorderRadius.circular(3),
                      ),
                    ),
                  ),
                  const SizedBox(height: 18),
                  Row(
                    children: [
                      Container(
                        padding: const EdgeInsets.all(10),
                        decoration: BoxDecoration(
                          color: AppColors.primary.withOpacity(0.15),
                          shape: BoxShape.circle,
                        ),
                        child: const Icon(Icons.pin_rounded, color: AppColors.primary, size: 24),
                      ),
                      const SizedBox(width: 14),
                      const Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'Verify 4-Digit Ride PIN',
                              style: TextStyle(fontSize: 18, fontWeight: FontWeight.w900),
                            ),
                            SizedBox(height: 2),
                            Text(
                              'Ask the customer for their secure start PIN',
                              style: TextStyle(fontSize: 12, color: Colors.grey),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 18),
                  if (localError != null) ...[
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      margin: const EdgeInsets.only(bottom: 14),
                      decoration: BoxDecoration(
                        color: Colors.red.withOpacity(0.12),
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(color: Colors.red.shade400, width: 1.2),
                      ),
                      child: Row(
                        children: [
                          const Icon(Icons.error_outline_rounded, color: Colors.red, size: 18),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              localError!,
                              style: const TextStyle(color: Colors.red, fontSize: 12, fontWeight: FontWeight.bold),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                  TextField(
                    controller: pinCtrl,
                    keyboardType: TextInputType.number,
                    maxLength: 4,
                    textAlign: TextAlign.center,
                    autofocus: true,
                    style: const TextStyle(
                      fontSize: 32,
                      fontWeight: FontWeight.w900,
                      letterSpacing: 16.0,
                      fontFamily: 'monospace',
                    ),
                    decoration: InputDecoration(
                      counterText: '',
                      hintText: '••••',
                      hintStyle: TextStyle(
                        color: Colors.grey.withOpacity(0.4),
                        letterSpacing: 16.0,
                      ),
                      filled: true,
                      fillColor: isDark ? const Color(0xFF1E293B) : const Color(0xFFF1F5F9),
                      border: OutlineInputBorder(
                        borderRadius: BorderRadius.circular(16),
                        borderSide: BorderSide.none,
                      ),
                      focusedBorder: OutlineInputBorder(
                        borderRadius: BorderRadius.circular(16),
                        borderSide: const BorderSide(color: AppColors.primary, width: 2),
                      ),
                    ),
                  ),
                  const SizedBox(height: 20),
                  ElevatedButton(
                    onPressed: isSubmitting
                        ? null
                        : () async {
                            final code = pinCtrl.text.trim();
                            if (code.length != 4) {
                              setModalState(() => localError = 'Please enter all 4 digits of the PIN.');
                              return;
                            }

                            setModalState(() {
                              isSubmitting = true;
                              localError = null;
                            });

                            final ok = await driver.updateRideStatus(rideId, 'in_progress', type: type, otp: code);
                            if (ok) {
                              if (Navigator.canPop(modalCtx)) {
                                Navigator.pop(modalCtx);
                              }
                              ScaffoldMessenger.of(context).showSnackBar(
                                const SnackBar(
                                  content: Text('✓ 4-Digit PIN Verified! Trip started.'),
                                  backgroundColor: AppColors.success,
                                ),
                              );
                            } else {
                              setModalState(() {
                                isSubmitting = false;
                                localError = driver.lastStatusError ?? driver.errorMessage ?? 'Invalid 4-digit PIN. Please re-check with customer.';
                              });
                            }
                          },
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.primary,
                      foregroundColor: Colors.black,
                      padding: const EdgeInsets.symmetric(vertical: 16),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
                      elevation: 2,
                    ),
                    child: isSubmitting
                        ? const SizedBox(
                            width: 22,
                            height: 22,
                            child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.black),
                          )
                        : const Row(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              Icon(Icons.check_circle_outline_rounded, size: 20),
                              SizedBox(width: 8),
                              Text(
                                'Verify & Start Trip',
                                style: TextStyle(fontSize: 16, fontWeight: FontWeight.w900),
                              ),
                            ],
                          ),
                  ),
                  const SizedBox(height: 8),
                  TextButton(
                    onPressed: () => Navigator.pop(modalCtx),
                    child: const Text('Cancel', style: TextStyle(color: Colors.grey)),
                  ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }

  Future<void> _confirmEndTrip(BuildContext context, int rideId, double fare, DriverProvider driver, {String currencySymbol = '\$', String type = 'ride', String paymentMethod = 'cash'}) async {
    final isDelivery = type.contains('delivery') || type.contains('package');
    final isBooking = type.contains('booking') || type.contains('chauffeur');
    final isCash = paymentMethod.toLowerCase().contains('cash');
    final dialogTitle = isDelivery ? 'Complete Delivery?' : (isBooking ? 'Complete Booking?' : 'End Ride?');
    final cashNotice = isCash ? ' (Collected directly in physical cash; no digital wallet credit).' : ' (Prepaid digitally; earnings will be credited to your in-app wallet).';
    final dialogContent = isDelivery
        ? 'Are you sure you want to mark this package delivered and collect the fare of $currencySymbol${fare.toStringAsFixed(0)}?$cashNotice'
        : (isBooking
            ? 'Are you sure you want to finish this chauffeur booking and collect $currencySymbol${fare.toStringAsFixed(0)}?$cashNotice'
            : 'Are you sure you want to end this trip and collect the fare of $currencySymbol${fare.toStringAsFixed(0)}?$cashNotice');
    final confirmBtnText = isDelivery ? '✓ Complete Delivery Now' : (isBooking ? '✓ End Booking Now' : '✓ End Trip Now');

    final confirmed = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        backgroundColor: AppColors.surfaceDark,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
        title: Row(
          children: [
            const Icon(Icons.check_circle_rounded, color: AppColors.success, size: 24),
            const SizedBox(width: 10),
            Text(dialogTitle, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 18)),
          ],
        ),
        content: Text(
          dialogContent,
          style: const TextStyle(color: AppColors.textLight, fontSize: 14),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Continue Trip', style: TextStyle(color: AppColors.textMuted)),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.success,
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(confirmBtnText, style: const TextStyle(fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );

    if (confirmed == true) {
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Row(
              children: [
                SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)),
                SizedBox(width: 12),
                Text('Completing & processing fare...'),
              ],
            ),
            duration: Duration(seconds: 4),
          ),
        );
      }
      final ok = await driver.updateRideStatus(rideId, 'completed', type: type);
      if (context.mounted) {
        ScaffoldMessenger.of(context).hideCurrentSnackBar();
        if (ok) {
          final completionMsg = isCash
              ? '🎉 Completed! Cash collected directly from rider.'
              : '🎉 Completed! Fare added to your wallet earnings.';
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(completionMsg),
              backgroundColor: AppColors.success,
              duration: const Duration(seconds: 4),
            ),
          );
        } else {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text('⚠️ Could not complete trip. Ensure the trip was started first.'),
              backgroundColor: AppColors.danger,
              duration: Duration(seconds: 3),
            ),
          );
        }
      }
    }
  }

  Future<void> _showCancelTripDialog(BuildContext context, Map<String, dynamic> ride, DriverProvider driver) async {
    final rawId = ride['id'] ?? ride['ride_id'] ?? ride['booking_id'] ?? ride['package_delivery_id'] ?? ride['code'] ?? '';
    final cleanIdStr = rawId.toString().replaceAll(RegExp(r'[^0-9]'), '');
    final rideId = int.tryParse(cleanIdStr) ?? (int.tryParse(rawId.toString()) ?? 0);

    String selectedReason = 'Passenger no-show';
    final reasons = [
      'Passenger no-show',
      'Vehicle issue / Flat tire',
      'Passenger requested cancellation',
      'Wrong pickup location',
      'Emergency',
      'Other',
    ];

    final confirmed = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (sheetCtx) => StatefulBuilder(
        builder: (ctx, setSheetState) => Container(
          decoration: const BoxDecoration(
            color: AppColors.surfaceDark,
            borderRadius: BorderRadius.vertical(top: Radius.circular(28)),
          ),
          padding: EdgeInsets.fromLTRB(24, 20, 24, MediaQuery.of(sheetCtx).viewInsets.bottom + 24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: Colors.white24,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
              ),
              const SizedBox(height: 18),
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(
                      color: AppColors.danger.withOpacity(0.15),
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(Icons.cancel_rounded, color: AppColors.danger, size: 24),
                  ),
                  const SizedBox(width: 14),
                  const Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Cancel Active Trip',
                          style: TextStyle(color: Colors.white, fontSize: 18, fontWeight: FontWeight.bold),
                        ),
                        SizedBox(height: 2),
                        Text(
                          'Select a reason to cancel',
                          style: TextStyle(color: AppColors.textMuted, fontSize: 12),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              ...reasons.map((r) => InkWell(
                    onTap: () => setSheetState(() => selectedReason = r),
                    borderRadius: BorderRadius.circular(12),
                    child: Container(
                      margin: const EdgeInsets.only(bottom: 8),
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                      decoration: BoxDecoration(
                        color: selectedReason == r ? AppColors.danger.withOpacity(0.12) : AppColors.backgroundDark,
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(
                          color: selectedReason == r ? AppColors.danger : Colors.white10,
                          width: selectedReason == r ? 1.5 : 1,
                        ),
                      ),
                      child: Row(
                        children: [
                          Icon(
                            selectedReason == r ? Icons.radio_button_checked : Icons.radio_button_off,
                            color: selectedReason == r ? AppColors.danger : AppColors.textMuted,
                            size: 18,
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Text(
                              r,
                              style: TextStyle(
                                color: selectedReason == r ? Colors.white : AppColors.textLight,
                                fontWeight: selectedReason == r ? FontWeight.bold : FontWeight.normal,
                                fontSize: 13,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  )),
              const SizedBox(height: 16),
              Row(
                children: [
                  Expanded(
                    child: SizedBox(
                      height: 50,
                      child: OutlinedButton(
                        onPressed: () => Navigator.pop(sheetCtx, false),
                        style: OutlinedButton.styleFrom(
                          foregroundColor: AppColors.textMuted,
                          side: const BorderSide(color: Colors.white24),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                        child: const Text('Keep Trip', style: TextStyle(fontWeight: FontWeight.bold)),
                      ),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: SizedBox(
                      height: 50,
                      child: ElevatedButton(
                        onPressed: () => Navigator.pop(sheetCtx, true),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.danger,
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                          elevation: 4,
                        ),
                        child: const Text('Confirm Cancel', style: TextStyle(fontWeight: FontWeight.bold)),
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );

    if (confirmed == true && context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Row(
            children: [
              SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)),
              SizedBox(width: 12),
              Text('Cancelling trip...'),
            ],
          ),
          duration: Duration(seconds: 2),
        ),
      );

      final ok = await driver.cancelRide(rideId > 0 ? rideId : rawId, reason: selectedReason, fallbackRide: ride);
      if (context.mounted) {
        ScaffoldMessenger.of(context).hideCurrentSnackBar();
        if (ok) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text('✓ Trip ${rideId > 0 ? "#$rideId " : ""}has been cancelled. You are now available for new rides.'),
              backgroundColor: AppColors.success,
            ),
          );
        } else {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text('Failed to cancel trip. Please check your network connection.'),
              backgroundColor: AppColors.danger,
            ),
          );
        }
      }
    }
  }

  /// Requirement 5: Active Chauffeur Switch Card for Upgraded Chauffeurs
  Widget _buildChauffeurSwitchCard(DriverProvider driver) {
    final isOnline = driver.activeChauffeurOnline;

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        gradient: LinearGradient(
          colors: isOnline
              ? [const Color(0xFF3B0764), const Color(0xFF581C87)]
              : [AppColors.surfaceDark, const Color(0xFF1E1B4B)],
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
        ),
        borderRadius: BorderRadius.circular(22),
        border: Border.all(
          color: isOnline ? const Color(0xFFA855F7) : Colors.white12,
          width: 1.5,
        ),
        boxShadow: [
          BoxShadow(
            color: isOnline ? const Color(0xFFA855F7).withOpacity(0.25) : Colors.black26,
            blurRadius: 18,
            offset: const Offset(0, 5),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 38,
                height: 38,
                decoration: BoxDecoration(
                  color: isOnline ? const Color(0xFFA855F7) : Colors.white10,
                  borderRadius: BorderRadius.circular(12),
                ),
                alignment: Alignment.center,
                child: const Text('🎩', style: TextStyle(fontSize: 20)),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
                          decoration: BoxDecoration(
                            color: isOnline
                                ? const Color(0xFFA855F7).withOpacity(0.3)
                                : Colors.white10,
                            borderRadius: BorderRadius.circular(6),
                          ),
                          child: const Text(
                            'VIP CHAUFFEUR',
                            style: TextStyle(
                              color: Color(0xFFD8B4FE),
                              fontWeight: FontWeight.w900,
                              fontSize: 9.5,
                              letterSpacing: 0.5,
                            ),
                          ),
                        ),
                        const SizedBox(width: 6),
                        Container(
                          width: 8,
                          height: 8,
                          decoration: BoxDecoration(
                            color: isOnline ? AppColors.success : AppColors.warning,
                            shape: BoxShape.circle,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 3),
                    Text(
                      isOnline ? 'CHAUFFEUR: ONLINE' : 'CHAUFFEUR: OFFLINE',
                      style: TextStyle(
                        color: isOnline ? Colors.white : AppColors.textLight,
                        fontWeight: FontWeight.w900,
                        fontSize: 14,
                      ),
                    ),
                  ],
                ),
              ),
              Transform.scale(
                scale: 0.88,
                child: Switch(
                  value: isOnline,
                  activeColor: const Color(0xFFA855F7),
                  activeTrackColor: const Color(0xFFA855F7).withOpacity(0.3),
                  inactiveThumbColor: AppColors.textMuted,
                  inactiveTrackColor: Colors.white10,
                  onChanged: driver.isLoading
                      ? null
                      : (_) async {
                          final ok = await driver.toggleChauffeurOnline();
                          if (mounted && ok) {
                            ScaffoldMessenger.of(context).showSnackBar(
                              SnackBar(
                                content: Text(
                                  driver.activeChauffeurOnline
                                      ? 'Active Chauffeur Switch turned ONLINE (Receiving Driver Hire requests & SMS alerts).'
                                      : 'Active Chauffeur Switch turned OFFLINE (No Driver Hire requests or SMS alerts while offline).',
                                  style: const TextStyle(fontWeight: FontWeight.w600),
                                ),
                                backgroundColor: driver.activeChauffeurOnline ? const Color(0xFF7E22CE) : AppColors.warning,
                                behavior: SnackBarBehavior.floating,
                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                duration: const Duration(seconds: 3),
                              ),
                            );
                          }
                        },
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: Colors.black.withOpacity(0.2),
              borderRadius: BorderRadius.circular(12),
            ),
            child: Row(
              children: [
                Icon(
                  isOnline ? Icons.check_circle_outline_rounded : Icons.pause_circle_outline_rounded,
                  size: 16,
                  color: isOnline ? AppColors.success : const Color(0xFFFBBF24),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    isOnline
                        ? 'Online mode: You will receive Chauffeur Hiring requests and SMS notifications.'
                        : 'Offline mode: You will NOT receive Chauffeur Hiring requests or SMS notifications until you switch Online.',
                    style: TextStyle(
                      color: isOnline ? Colors.white70 : const Color(0xFFFDE68A),
                      fontSize: 11.5,
                      fontWeight: FontWeight.w500,
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildOnlineStatusCard(DriverProvider driver) {
    final isLocked = driver.isCommissionLocked;
    final hasWarning = driver.commissionWalletBalance >= 100;

    return GestureDetector(
      onTap: driver.isLoading
          ? null
          : () {
              if (isLocked) {
                Navigator.push(
                  context,
                  MaterialPageRoute(builder: (_) => const DriverEarningsScreen()),
                );
                ScaffoldMessenger.of(context).showSnackBar(
                  const SnackBar(
                    content: Text(
                      '🔒 Driver Switch is locked due to unpaid commission exceeding 7 days. Top up your wallet to unlock!',
                      style: TextStyle(fontWeight: FontWeight.bold),
                    ),
                    backgroundColor: AppColors.danger,
                  ),
                );
                return;
              }
              _handleToggleOnline(driver);
            },
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
        decoration: BoxDecoration(
          gradient: LinearGradient(
            colors: isLocked
                ? [const Color(0xFF7F1D1D), const Color(0xFF991B1B)]
                : (driver.isOnline
                    ? [const Color(0xFF064E3B), const Color(0xFF065F46)]
                    : [AppColors.surfaceDark, const Color(0xFF1E293B)]),
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          borderRadius: BorderRadius.circular(22),
          border: Border.all(
            color: isLocked
                ? AppColors.danger
                : (driver.isOnline ? AppColors.success : Colors.white10),
            width: 1.5,
          ),
          boxShadow: [
            BoxShadow(
              color: isLocked
                  ? AppColors.danger.withOpacity(0.25)
                  : (driver.isOnline ? AppColors.success.withOpacity(0.2) : Colors.black26),
              blurRadius: 18,
              offset: const Offset(0, 5),
            ),
          ],
        ),
        child: Column(
          children: [
            Row(
              children: [
                if (isLocked)
                  const Icon(Icons.lock_rounded, color: Colors.amberAccent, size: 18)
                else
                  Container(
                    width: 12,
                    height: 12,
                    decoration: BoxDecoration(
                      color: driver.isOnline ? AppColors.success : AppColors.textMuted,
                      shape: BoxShape.circle,
                    ),
                  ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    isLocked
                        ? 'DRIVER SWITCH LOCKED (UNPAID COMMISSION)'
                        : (driver.isOnline ? 'ONLINE & ACCEPTING JOBS' : 'YOU ARE OFFLINE'),
                    style: TextStyle(
                      color: isLocked
                          ? Colors.amberAccent
                          : (driver.isOnline ? Colors.white : AppColors.textMuted),
                      fontWeight: FontWeight.w900,
                      fontSize: 12.5,
                      letterSpacing: 0.3,
                    ),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
                const SizedBox(width: 6),
                driver.isLoading
                    ? const SizedBox(
                        width: 24,
                        height: 24,
                        child: CircularProgressIndicator(
                          strokeWidth: 2.5,
                          color: AppColors.primary,
                        ),
                      )
                    : Transform.scale(
                        scale: 0.88,
                        child: Switch(
                          value: isLocked ? false : driver.isOnline,
                          activeColor: AppColors.success,
                          activeTrackColor: AppColors.success.withOpacity(0.3),
                          inactiveThumbColor: isLocked ? Colors.redAccent : AppColors.textMuted,
                          inactiveTrackColor: Colors.white10,
                          onChanged: (driver.isLoading || isLocked)
                              ? null
                              : (_) => _handleToggleOnline(driver),
                        ),
                      ),
              ],
            ),
            const SizedBox(height: 10),
            Text(
              isLocked
                  ? 'Your Driver Switch has been turned off and locked because your Cash Commission Wallet exceeded the 7-day payment deadline. Pay your outstanding commission to automatically turn on and unlock your Driver Switch.'
                  : (driver.isOnline
                      ? 'Your GPS is transmitting live. Nearby ride & delivery orders will ring with a loud ringtone.'
                      : 'Turn your status online to start receiving ride and delivery orders.'),
              style: TextStyle(
                color: Colors.white.withOpacity(0.85),
                fontSize: 12.5,
                height: 1.35,
              ),
            ),
            if (isLocked || hasWarning) ...[
              const SizedBox(height: 12),
              Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: Colors.black.withOpacity(0.28),
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(
                    color: isLocked ? Colors.redAccent : Colors.amberAccent.withOpacity(0.6),
                  ),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Icon(
                          isLocked ? Icons.lock_clock_rounded : Icons.warning_amber_rounded,
                          color: Colors.amberAccent,
                          size: 16,
                        ),
                        const SizedBox(width: 8),
                        const Expanded(
                          child: Text(
                            'Kindly top up your wallet balance within 7 days for Commission Deduction or risk deactivation.',
                            style: TextStyle(
                              color: Colors.amberAccent,
                              fontSize: 11.5,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    SizedBox(
                      height: 36,
                      child: ElevatedButton.icon(
                        onPressed: () {
                          Navigator.push(
                            context,
                            MaterialPageRoute(builder: (_) => const DriverEarningsScreen()),
                          );
                        },
                        style: ElevatedButton.styleFrom(
                          backgroundColor: const Color(0xFFF97316),
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                        ),
                        icon: const Icon(Icons.account_balance_wallet_rounded, size: 15),
                        label: Text(
                          isLocked ? 'Pay Commission & Unlock Switch' : 'Top Up Wallet for Commission Deduction',
                          style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.bold),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _buildIncentiveQuickBanner(BuildContext context) {
    return GestureDetector(
      onTap: () {
        Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => const IncentivesScreen()),
        );
      },
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        decoration: BoxDecoration(
          gradient: const LinearGradient(
            colors: [Color(0xFF1E1B4B), Color(0xFF312E81)],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          borderRadius: BorderRadius.circular(18),
          border: Border.all(color: AppColors.primary.withOpacity(0.35), width: 1.2),
          boxShadow: [
            BoxShadow(
              color: AppColors.primary.withOpacity(0.08),
              blurRadius: 12,
              offset: const Offset(0, 4),
            ),
          ],
        ),
        child: Row(
          children: [
            Container(
              padding: const EdgeInsets.all(8),
              decoration: BoxDecoration(
                color: AppColors.primary.withOpacity(0.15),
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Icon(Icons.card_giftcard_rounded, color: AppColors.primary, size: 22),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: const [
                  Text(
                    "Today's Incentive Program",
                    style: TextStyle(
                      color: AppColors.textLight,
                      fontWeight: FontWeight.w800,
                      fontSize: 13,
                    ),
                  ),
                  SizedBox(height: 2),
                  Text(
                    'Complete ride targets to earn cash bonuses',
                    style: TextStyle(
                      color: AppColors.textMuted,
                      fontSize: 11,
                    ),
                  ),
                ],
              ),
            ),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
              decoration: BoxDecoration(
                color: AppColors.primary,
                borderRadius: BorderRadius.circular(8),
              ),
              child: const Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    'VIEW',
                    style: TextStyle(
                      color: AppColors.backgroundDark,
                      fontSize: 10,
                      fontWeight: FontWeight.w900,
                    ),
                  ),
                  SizedBox(width: 3),
                  Icon(Icons.arrow_forward_ios_rounded, color: AppColors.backgroundDark, size: 9),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildVerificationQuickBanner(BuildContext context) {
    return GestureDetector(
      onTap: () {
        Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => const VerificationDocumentsScreen()),
        );
      },
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        decoration: BoxDecoration(
          gradient: const LinearGradient(
            colors: [Color(0xFF0F172A), Color(0xFF1E293B)],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          borderRadius: BorderRadius.circular(18),
          border: Border.all(color: AppColors.primary.withOpacity(0.35), width: 1.2),
          boxShadow: [
            BoxShadow(
              color: AppColors.primary.withOpacity(0.06),
              blurRadius: 10,
              offset: const Offset(0, 3),
            ),
          ],
        ),
        child: Row(
          children: [
            Container(
              padding: const EdgeInsets.all(8),
              decoration: BoxDecoration(
                color: AppColors.primary.withOpacity(0.15),
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Icon(Icons.verified_user_rounded, color: AppColors.primary, size: 22),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: const [
                  Text(
                    'Document Verification',
                    style: TextStyle(
                      color: AppColors.textLight,
                      fontWeight: FontWeight.w800,
                      fontSize: 13,
                    ),
                  ),
                  SizedBox(height: 2),
                  Text(
                    'Vehicle Certs, ID Card & Driver License',
                    style: TextStyle(
                      color: AppColors.textMuted,
                      fontSize: 11,
                    ),
                  ),
                ],
              ),
            ),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
              decoration: BoxDecoration(
                color: AppColors.primary,
                borderRadius: BorderRadius.circular(8),
              ),
              child: const Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    'VERIFY',
                    style: TextStyle(
                      color: AppColors.backgroundDark,
                      fontSize: 10,
                      fontWeight: FontWeight.w900,
                    ),
                  ),
                  SizedBox(width: 3),
                  Icon(Icons.arrow_forward_ios_rounded, color: AppColors.backgroundDark, size: 9),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildActiveRideCard(BuildContext context, Map<String, dynamic> ride, DriverProvider driver) {
    final fare = ride['fare'] != null ? double.tryParse(ride['fare'].toString()) ?? 0.0 : 0.0;
    final countryProv = Provider.of<CountryProvider>(context, listen: false);
    final currSym = (ride['currency_symbol'] ?? countryProv.currencySymbol).toString();
    final rawStatus = (ride['status'] ?? 'accepted').toString();
    final status = rawStatus.replaceAll('_', ' ').toUpperCase();
    final riderName = (ride['rider_name'] ?? ride['rider']?['name'] ?? ride['passenger_name'] ?? ride['customer_name'] ?? 'Customer').toString();
    final rideId = int.tryParse(ride['id']?.toString() ?? '0') ?? 0;
    final rideType = (ride['type'] ?? 'ride').toString().toLowerCase();
    final isDelivery = rideType.contains('delivery') || rideType.contains('package');
    final isBooking = rideType.contains('booking') || rideType.contains('chauffeur');
    final category = (ride['package_category'] ?? ride['category'] ?? '').toString();
    final hasRx = ride['has_prescription'] == true || (ride['prescriptions'] is List && (ride['prescriptions'] as List).isNotEmpty);
    final isPharmeasy = isDelivery && (category.toLowerCase() == 'pharmeasy' || hasRx);
    final typeBadge = isPharmeasy ? '💊 #PHARMEASY-$rideId' : (isDelivery ? '#DEL-$rideId' : (isBooking ? '#DRV-$rideId' : '#RIDE-$rideId'));

    return Card(
      color: AppColors.surfaceDark,
      margin: const EdgeInsets.only(bottom: 16),
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(22),
        side: BorderSide(color: isPharmeasy ? const Color(0xFF10B981) : AppColors.success, width: 2),
      ),
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                      decoration: BoxDecoration(
                        color: (isPharmeasy ? const Color(0xFF10B981) : AppColors.success).withOpacity(0.15),
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: Row(
                        children: [
                          Icon(
                            isPharmeasy
                                ? Icons.local_pharmacy_rounded
                                : (isDelivery ? Icons.local_shipping_rounded : (isBooking ? Icons.badge_rounded : Icons.circle)),
                            color: isPharmeasy ? const Color(0xFF10B981) : AppColors.success,
                            size: isDelivery || isBooking ? 12 : 8,
                          ),
                          const SizedBox(width: 6),
                          Text(
                            isPharmeasy ? 'RX DELIVERY • $status' : status,
                            style: TextStyle(
                              color: isPharmeasy ? const Color(0xFF10B981) : AppColors.success,
                              fontWeight: FontWeight.w800,
                              fontSize: 11,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    Text(
                      typeBadge,
                      style: TextStyle(
                        color: isPharmeasy ? const Color(0xFF10B981) : AppColors.textMuted,
                        fontSize: 12,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ],
                ),
                Text(
                  '$currSym${fare.toStringAsFixed(0)}',
                  style: const TextStyle(
                    color: AppColors.success,
                    fontWeight: FontWeight.w900,
                    fontSize: 22,
                  ),
                ),
              ],
            ),

            // Unified Payment Method Badge
            Builder(builder: (_) {
              final rawMethod = (ride['payment_method'] ?? ride['payment']?['method'] ?? 'cash').toString().toLowerCase();
              String payName = 'Cash Direct Pay';
              String payDesc = 'Collect physical cash';
              Color payColor = const Color(0xFF10B981);
              IconData payIcon = Icons.payments_rounded;

              if (rawMethod.contains('stripe') || rawMethod.contains('card')) {
                payName = 'Stripe (Cards & Apple Pay)';
                payDesc = 'Prepaid online • No cash collection';
                payColor = const Color(0xFF6366F1);
                payIcon = Icons.credit_card_rounded;
              } else if (rawMethod.contains('momo')) {
                payName = 'MoMo Pay';
                payDesc = 'Prepaid via Mobile Money';
                payColor = const Color(0xFFFFCC00);
                payIcon = Icons.phone_android_rounded;
              } else if (rawMethod.contains('wallet')) {
                payName = 'RideMyCars Wallet';
                payDesc = 'Prepaid via In-App Balance';
                payColor = const Color(0xFFF59E0B);
                payIcon = Icons.account_balance_wallet_rounded;
              }

              return Container(
                margin: const EdgeInsets.only(top: 8, bottom: 4),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: payColor.withOpacity(0.12),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: payColor.withOpacity(0.35)),
                ),
                child: Row(
                  children: [
                    Icon(payIcon, size: 16, color: payColor),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        '$payName • $payDesc',
                        style: TextStyle(
                          color: payColor,
                          fontSize: 11,
                          fontWeight: FontWeight.bold,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                  ],
                ),
              );
            }),

            // Requested Date & Time Badge
            Builder(builder: (_) {
              final rawCreated = ride['created_at'];
              final reqFormatted = ride['request_time_formatted'];
              final reqHuman = ride['request_time_human'];
              String displayTime = 'Recent';
              if (reqFormatted != null && reqFormatted.toString().isNotEmpty) {
                displayTime = reqFormatted.toString();
              } else if (rawCreated != null && rawCreated.toString().isNotEmpty) {
                try {
                  final dt = DateTime.parse(rawCreated.toString()).toLocal();
                  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                  final m = months[dt.month - 1];
                  final d = dt.day.toString().padLeft(2, '0');
                  final y = dt.year;
                  final hour = dt.hour % 12 == 0 ? 12 : dt.hour % 12;
                  final min = dt.minute.toString().padLeft(2, '0');
                  final ampm = dt.hour >= 12 ? 'PM' : 'AM';
                  displayTime = '$d $m $y • $hour:$min $ampm';
                } catch (_) {
                  displayTime = rawCreated.toString();
                }
              }

              final pickupDate = ride['pickup_date']?.toString();
              final pickupTime = ride['pickup_time']?.toString();
              final hasScheduled = (pickupDate != null && pickupDate.isNotEmpty && pickupDate != 'null') ||
                  (pickupTime != null && pickupTime.isNotEmpty && pickupTime != 'null');

              return Container(
                margin: const EdgeInsets.only(top: 8, bottom: 2),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: Colors.white.withOpacity(0.04),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: Colors.white10),
                ),
                child: Row(
                  children: [
                    const Icon(Icons.schedule_rounded, color: AppColors.primary, size: 14),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        'Requested: $displayTime${reqHuman != null ? ' ($reqHuman)' : ''}',
                        style: const TextStyle(
                          color: AppColors.textLight,
                          fontSize: 11.5,
                          fontWeight: FontWeight.w600,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                    if (hasScheduled) ...[
                      const SizedBox(width: 6),
                      Text(
                        '• Pickup: ${pickupDate ?? ''} ${pickupTime ?? ''}'.trim(),
                        style: const TextStyle(
                          color: Colors.amber,
                          fontSize: 10.5,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ],
                ),
              );
            }),

            const SizedBox(height: 12),
            Row(
              children: [
                Icon(isDelivery ? Icons.inventory_2_rounded : (isBooking ? Icons.badge_rounded : Icons.person), color: AppColors.primary, size: 16),
                const SizedBox(width: 6),
                Text(
                  isDelivery ? 'Sender: $riderName' : (isBooking ? 'Client: $riderName' : 'Rider: $riderName'),
                  style: const TextStyle(color: AppColors.textLight, fontSize: 14, fontWeight: FontWeight.bold),
                ),
              ],
            ),
            const SizedBox(height: 12),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: AppColors.backgroundDark,
                borderRadius: BorderRadius.circular(14),
                border: Border.all(color: Colors.white10),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Icon(Icons.circle, color: AppColors.success, size: 12),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          '${ride['pickup_location']}',
                          style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.w600),
                        ),
                      ),
                    ],
                  ),
                  const Padding(
                    padding: EdgeInsets.only(left: 5),
                    child: SizedBox(height: 12, child: VerticalDivider(color: Colors.white24, width: 2)),
                  ),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Icon(Icons.location_on_rounded, color: AppColors.danger, size: 14),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          '${ride['dropoff_location']}',
                          style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.w600),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),

            // Direct Status Update Buttons right on the card!
            if (rawStatus == 'accepted' || rawStatus == 'driver_assigned' || rawStatus == 'confirmed') ...[
              Row(
                children: [
                  Expanded(
                    child: SizedBox(
                      height: 46,
                      child: ElevatedButton.icon(
                        onPressed: () async {
                          ScaffoldMessenger.of(context).showSnackBar(
                            const SnackBar(content: Text('Updating status to En Route...'), duration: Duration(seconds: 1)),
                          );
                          final ok = await driver.updateRideStatus(rideId, 'en_route', type: rideType);
                          if (context.mounted && !ok) {
                            ScaffoldMessenger.of(context).showSnackBar(
                              const SnackBar(content: Text('Could not update status. Please retry.'), backgroundColor: AppColors.danger),
                            );
                          }
                        },
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.info,
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                        ),
                        icon: Icon(isDelivery ? Icons.local_shipping_rounded : Icons.directions_car_rounded, size: 18),
                        label: FittedBox(
                          fit: BoxFit.scaleDown,
                          child: Text(isDelivery ? '📦 En Route' : '🚗 En Route', style: const TextStyle(fontWeight: FontWeight.bold)),
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: SizedBox(
                      height: 46,
                      child: ElevatedButton.icon(
                        onPressed: () async {
                          ScaffoldMessenger.of(context).showSnackBar(
                            const SnackBar(content: Text('Updating status to Arrived...'), duration: Duration(seconds: 1)),
                          );
                          final ok = await driver.updateRideStatus(rideId, 'arrived', type: rideType);
                          if (context.mounted && !ok) {
                            ScaffoldMessenger.of(context).showSnackBar(
                              const SnackBar(content: Text('Could not update status. Please retry.'), backgroundColor: AppColors.danger),
                            );
                          }
                        },
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.warning,
                          foregroundColor: Colors.black,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                        ),
                        icon: const Icon(Icons.location_on_rounded, size: 18),
                        label: const FittedBox(
                          fit: BoxFit.scaleDown,
                          child: Text('📍 Arrived', style: TextStyle(fontWeight: FontWeight.bold)),
                        ),
                      ),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              SizedBox(
                height: 46,
                child: OutlinedButton.icon(
                  onPressed: () => _showCancelTripDialog(context, ride, driver),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.danger,
                    side: const BorderSide(color: AppColors.danger),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                  ),
                  icon: const Icon(Icons.close_rounded, size: 18),
                  label: const Text('Cancel Booking', style: TextStyle(fontWeight: FontWeight.bold)),
                ),
              ),
            ] else if (rawStatus == 'en_route') ...[
              Row(
                children: [
                  Expanded(
                    flex: 3,
                    child: SizedBox(
                      height: 48,
                      child: ElevatedButton.icon(
                        onPressed: () async {
                          await driver.updateRideStatus(rideId, 'arrived', type: rideType);
                        },
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.warning,
                          foregroundColor: Colors.black,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                        icon: const Icon(Icons.location_on_rounded, size: 18),
                        label: Text(isDelivery ? '📍 Arrived at Sender' : '📍 Arrived at Pickup', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    flex: 2,
                    child: SizedBox(
                      height: 48,
                      child: ElevatedButton.icon(
                        onPressed: () => _showCancelTripDialog(context, ride, driver),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.danger,
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                        icon: const Icon(Icons.close_rounded, size: 16),
                        label: const Text('Cancel', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12)),
                      ),
                    ),
                  ),
                ],
              ),
            ] else if (rawStatus == 'arrived') ...[
              Row(
                children: [
                  Expanded(
                    flex: 3,
                    child: SizedBox(
                      height: 48,
                      child: ElevatedButton.icon(
                        onPressed: () async {
                          if (!isDelivery && !isBooking) {
                            await _promptStartRidePin(context, rideId, driver, type: rideType);
                          } else {
                            await driver.updateRideStatus(rideId, 'in_progress', type: rideType);
                          }
                        },
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.success,
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                        icon: const Icon(Icons.play_arrow_rounded, size: 20),
                        label: Text(isDelivery ? '▶ Start Delivery Transit' : '▶ Start Trip / Ride', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    flex: 2,
                    child: SizedBox(
                      height: 48,
                      child: ElevatedButton.icon(
                        onPressed: () => _showCancelTripDialog(context, ride, driver),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: AppColors.danger,
                          foregroundColor: Colors.white,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                        icon: const Icon(Icons.close_rounded, size: 16),
                        label: const Text('Cancel', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12)),
                      ),
                    ),
                  ),
                ],
              ),
            ] else if (rawStatus == 'in_progress' || rawStatus == 'started' || rawStatus == 'on_trip' || rawStatus == 'picked_up' || rawStatus == 'in_transit') ...[
              SizedBox(
                height: 52,
                child: ElevatedButton.icon(
                  onPressed: () => _confirmEndTrip(context, rideId, fare, driver, currencySymbol: currSym, type: rideType, paymentMethod: (ride['payment_method'] ?? 'cash').toString()),
                  style: ElevatedButton.styleFrom(
                    backgroundColor: AppColors.success,
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                    elevation: 4,
                  ),
                  icon: const Icon(Icons.check_circle_rounded, size: 22),
                  label: Text(
                    isDelivery ? '✓ Complete Delivery & Collect Fare' : (isBooking ? '✓ Complete Booking & Collect Fare' : '✓ Complete Trip & Collect Fare'),
                    style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 15),
                  ),
                ),
              ),
            ],

            const SizedBox(height: 12),
            Row(
              children: [
                Expanded(
                  flex: 3,
                  child: OutlinedButton.icon(
                    onPressed: () {
                      Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => ActiveTripScreen(ride: ride)),
                      );
                    },
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.primary,
                      side: const BorderSide(color: AppColors.primary, width: 1.5),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      padding: const EdgeInsets.symmetric(vertical: 12),
                    ),
                    icon: const Icon(Icons.navigation_rounded, size: 18),
                    label: const Text('Live Navigation', style: TextStyle(fontWeight: FontWeight.bold)),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  flex: 2,
                  child: OutlinedButton.icon(
                    onPressed: () => _showCancelTripDialog(context, ride, driver),
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.danger,
                      side: BorderSide(color: AppColors.danger.withOpacity(0.6), width: 1.5),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      padding: const EdgeInsets.symmetric(vertical: 12),
                    ),
                    icon: const Icon(Icons.cancel_outlined, size: 16),
                    label: const Text('Cancel', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildPendingVerificationCard(BuildContext context, Map<String, dynamic> item, DriverProvider driver) {
    final type = item['type'] ?? 'ride';
    final typeLabel = (item['type_label'] ?? (type == 'driver_booking' ? 'Chauffeur Booking' : 'Ride Service')).toString().toUpperCase();
    final code = item['code'] ?? item['id']?.toString() ?? '';
    final customer = item['customer_name'] ?? 'Customer';
    final amount = (item['amount'] as num?)?.toDouble() ?? 0.0;
    final pickup = item['pickup'] ?? 'N/A';
    final dropoff = item['dropoff'] ?? 'N/A';
    final rawSchedule = (item['schedule'] ?? 'Immediate').toString().trim();
    final schedule = rawSchedule.toLowerCase().contains('immediate') ? 'Immediate (Now)' : rawSchedule;
    final vehicle = item['vehicle'] ?? 'Standard';
    final countryProv = Provider.of<CountryProvider>(context, listen: false);
    final currSym = (item['currency_symbol'] ?? countryProv.currencySymbol).toString();

    // Auto-convert price based on driver's active country/currency or use backend formatted price
    final formattedBackend = item['formatted_amount']?.toString();
    final String priceDisplay;
    if (formattedBackend != null && formattedBackend.trim().isNotEmpty) {
      priceDisplay = formattedBackend.trim();
    } else {
      double displayAmount = amount;
      final rawCurrency = (item['currency'] ?? '').toString().toUpperCase();
      if ((rawCurrency == 'USD' || rawCurrency.isEmpty) &&
          countryProv.currencyCode != 'USD' &&
          countryProv.priceMultiplier > 1.0) {
        displayAmount = amount * countryProv.priceMultiplier;
      }
      priceDisplay = '$currSym${displayAmount.toStringAsFixed(0)}';
    }

    final rawPayMethod = (item['payment_method'] ?? 'cash').toString().toLowerCase();
    final bool isCardPay = rawPayMethod.contains('stripe') || rawPayMethod.contains('card');
    final bool isMomoPay = rawPayMethod.contains('momo') || rawPayMethod.contains('mobile');
    final bool isWalletPay = rawPayMethod.contains('wallet');
    final String payBadgeLabel = (item['payment_label'] != null && item['payment_label'].toString().trim().isNotEmpty)
        ? item['payment_label'].toString()
        : (isCardPay
            ? 'Card Payment Verification'
            : (isMomoPay
                ? 'MoMo Payment • Verify Booking'
                : (isWalletPay ? 'Wallet Payment • Verify Booking' : 'Cash Payment • Verify Booking')));
    final IconData payBadgeIcon = isCardPay
        ? Icons.credit_card_rounded
        : (isMomoPay
            ? Icons.phone_android_rounded
            : (isWalletPay ? Icons.account_balance_wallet_rounded : Icons.payments_rounded));
    final Color payBadgeColor = isCardPay
        ? const Color(0xFF818CF8)
        : (isMomoPay ? Colors.amber : const Color(0xFF34D399));

    Color typeColor = Colors.amber;
    if (type == 'driver_booking') {
      typeColor = AppColors.purple;
    } else if (type == 'package_delivery') {
      typeColor = AppColors.info;
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: Colors.amber.withOpacity(0.5), width: 1.5),
        boxShadow: [
          BoxShadow(
            color: Colors.amber.withOpacity(0.1),
            blurRadius: 16,
            offset: const Offset(0, 4),
          ),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Top Header: Type badge and Amount
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                        decoration: BoxDecoration(
                          color: typeColor.withOpacity(0.2),
                          borderRadius: BorderRadius.circular(8),
                          border: Border.all(color: typeColor, width: 1),
                        ),
                        child: Text(
                          typeLabel,
                          style: TextStyle(
                            color: typeColor,
                            fontSize: 10,
                            fontWeight: FontWeight.w900,
                            letterSpacing: 0.5,
                          ),
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        'Booking ID: #$code',
                        style: const TextStyle(
                          color: AppColors.textLight,
                          fontWeight: FontWeight.bold,
                          fontSize: 15,
                        ),
                      ),
                      Text(
                        'Customer: $customer',
                        style: const TextStyle(color: AppColors.textMuted, fontSize: 12),
                      ),
                    ],
                  ),
                ),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    Text(
                      priceDisplay,
                      style: const TextStyle(
                        color: AppColors.success,
                        fontWeight: FontWeight.w900,
                        fontSize: 18,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(payBadgeIcon, color: payBadgeColor, size: 12),
                        const SizedBox(width: 4),
                        Text(
                          payBadgeLabel,
                          style: TextStyle(color: payBadgeColor, fontSize: 10, fontWeight: FontWeight.bold),
                        ),
                      ],
                    ),
                  ],
                ),
              ],
            ),
            const SizedBox(height: 12),

            // Details Container
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: AppColors.backgroundDark,
                borderRadius: BorderRadius.circular(14),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text('📍 ', style: TextStyle(fontSize: 12)),
                      const Text('Pickup: ', style: TextStyle(color: AppColors.textMuted, fontSize: 12, fontWeight: FontWeight.bold)),
                      Expanded(
                        child: Text(
                          pickup,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text('🏁 ', style: TextStyle(fontSize: 12)),
                      const Text('Dropoff: ', style: TextStyle(color: AppColors.textMuted, fontSize: 12, fontWeight: FontWeight.bold)),
                      Expanded(
                        child: Text(
                          dropoff,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Row(
                    children: [
                      const Text('📅 ', style: TextStyle(fontSize: 12)),
                      const Text('Date & Time: ', style: TextStyle(color: AppColors.textMuted, fontSize: 12, fontWeight: FontWeight.bold)),
                      Expanded(
                        child: Text(
                          schedule,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Row(
                    children: [
                      const Text('🚘 ', style: TextStyle(fontSize: 12)),
                      const Text('Vehicle Info: ', style: TextStyle(color: AppColors.textMuted, fontSize: 12, fontWeight: FontWeight.bold)),
                      Expanded(
                        child: Text(
                          vehicle,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),

            // Action Buttons (Balanced 50/50, clean single-line icons & text)
            Row(
              children: [
                Expanded(
                  flex: 1,
                  child: SizedBox(
                    height: 44,
                    child: OutlinedButton(
                      onPressed: () async {
                        final confirmed = await showDialog<bool>(
                          context: context,
                          builder: (ctx) => AlertDialog(
                            backgroundColor: AppColors.surfaceDark,
                            title: const Text('Reject Verification', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold)),
                            content: const Text(
                              'Are you sure you want to reject this booking verification request?',
                              style: TextStyle(color: AppColors.textMuted),
                            ),
                            actions: [
                              TextButton(
                                onPressed: () => Navigator.pop(ctx, false),
                                child: const Text('Cancel', style: TextStyle(color: AppColors.textMuted)),
                              ),
                              ElevatedButton(
                                style: ElevatedButton.styleFrom(backgroundColor: AppColors.danger),
                                onPressed: () => Navigator.pop(ctx, true),
                                child: const Text('Reject', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold)),
                              ),
                            ],
                          ),
                        );

                        if (confirmed == true) {
                          final sId = int.tryParse(item['id']?.toString().replaceAll(RegExp(r'[^0-9]'), '') ?? '0') ?? 0;
                          final ok = await driver.verifyBooking(
                            serviceType: type,
                            serviceId: sId,
                            action: 'reject',
                            rejectionReason: 'Driver schedule or vehicle mismatch',
                          );
                          if (context.mounted && ok) {
                            ScaffoldMessenger.of(context).showSnackBar(
                              const SnackBar(content: Text('Verification rejected.')),
                            );
                          }
                        }
                      },
                      style: OutlinedButton.styleFrom(
                        foregroundColor: AppColors.danger,
                        backgroundColor: AppColors.danger.withOpacity(0.08),
                        side: BorderSide(color: AppColors.danger.withOpacity(0.6), width: 1.2),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                        padding: const EdgeInsets.symmetric(horizontal: 10),
                      ),
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: const [
                            Icon(Icons.close_rounded, size: 16, color: AppColors.danger),
                            SizedBox(width: 6),
                            Text(
                              'Reject',
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                fontSize: 13,
                                letterSpacing: 0.3,
                                color: AppColors.danger,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  flex: 1,
                  child: SizedBox(
                    height: 44,
                    child: ElevatedButton(
                      onPressed: () async {
                        final sId = int.tryParse(item['id']?.toString().replaceAll(RegExp(r'[^0-9]'), '') ?? '0') ?? 0;
                        final ok = await driver.verifyBooking(
                          serviceType: type,
                          serviceId: sId,
                          action: 'approve',
                        );
                        if (context.mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(
                              content: Text(ok ? '✓ Booking details verified and approved!' : 'Failed to approve verification.'),
                              backgroundColor: ok ? AppColors.success : AppColors.danger,
                            ),
                          );
                        }
                      },
                      style: ElevatedButton.styleFrom(
                        backgroundColor: AppColors.success,
                        foregroundColor: Colors.white,
                        elevation: 3,
                        shadowColor: AppColors.success.withOpacity(0.4),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                        padding: const EdgeInsets.symmetric(horizontal: 10),
                      ),
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: const [
                            Icon(Icons.check_circle_rounded, size: 16, color: Colors.white),
                            SizedBox(width: 6),
                            Text(
                              'Approve & Verify',
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                fontSize: 13,
                                letterSpacing: 0.3,
                                color: Colors.white,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildAvailableJobCard(BuildContext context, Map<String, dynamic> job, DriverProvider driver) {
    final fare = double.tryParse((job['fare'] ?? job['total_price'] ?? '0').toString()) ?? 0.0;
    final countryProv = Provider.of<CountryProvider>(context, listen: false);
    final currSym = (job['currency_symbol'] ?? countryProv.currencySymbol).toString();
    final pickup = job['pickup_location'] ?? 'Pickup location';
    final dropoff = job['dropoff_location'] ?? 'Destination';
    final customerName = (job['customer_name'] ?? job['rider_name'] ?? job['client_name'] ?? 'Customer').toString();
    final customerPhone = job['customer_phone'] ?? job['rider_phone'] ?? job['client_phone'];
    final pocName = job['poc_name'];
    final pocPhone = job['poc_phone'];
    final bool hasPoc = pocName != null && pocName.toString().isNotEmpty && pocName.toString() != customerName;
    final vehicleType = job['vehicle_type'] ?? 'Standard';
    final isDriverBooking = job['type'] == 'driver_booking';
    final isDelivery = job['type'] == 'package_delivery' || job['package_delivery_id'] != null;
    final isBackup = job['is_backup'] == true || job['assignment_type'] == 'backup';

    Color badgeColor = AppColors.primary;
    IconData badgeIcon = Icons.local_taxi_rounded;
    String badgeLabel = '$vehicleType RIDE';

    if (isBackup) {
      badgeColor = Colors.amber;
      badgeIcon = Icons.shield_rounded;
      badgeLabel = 'PROXIMITY BACKUP';
    } else if (isDriverBooking) {
      badgeColor = AppColors.purple;
      badgeIcon = Icons.airline_seat_recline_extra_rounded;
      badgeLabel = 'DRIVER HIRING';
    } else if (isDelivery) {
      badgeColor = AppColors.info;
      badgeIcon = Icons.local_shipping_rounded;
      badgeLabel = 'PACKAGE DELIVERY';
    }

    final rawRemaining = job['remaining_seconds'];
    final rawExpiresAt = job['expires_at'];
    int remainingSecs = 0;
    if (rawRemaining != null) {
      remainingSecs = int.tryParse(rawRemaining.toString()) ?? 0;
    } else if (rawExpiresAt != null) {
      try {
        final exp = DateTime.parse(rawExpiresAt.toString()).toLocal();
        final diff = exp.difference(DateTime.now()).inSeconds;
        remainingSecs = diff > 0 ? diff : 0;
      } catch (_) {}
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: badgeColor.withOpacity(0.4), width: 1.5),
        boxShadow: [
          BoxShadow(
            color: badgeColor.withOpacity(0.12),
            blurRadius: 18,
            offset: const Offset(0, 6),
          ),
        ],
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          borderRadius: BorderRadius.circular(22),
          onTap: () => _openJobDialog(job, driver),
          child: Padding(
            padding: const EdgeInsets.all(18),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
            // Header Row: Type Badge & Fare
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
                  decoration: BoxDecoration(
                    color: badgeColor.withOpacity(0.2),
                    borderRadius: BorderRadius.circular(10),
                    border: Border.all(
                      color: badgeColor,
                      width: 1,
                    ),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        badgeIcon,
                        size: 14,
                        color: badgeColor,
                      ),
                      const SizedBox(width: 6),
                      Text(
                        badgeLabel,
                        style: TextStyle(
                          color: badgeColor,
                          fontSize: 11,
                          fontWeight: FontWeight.w900,
                          letterSpacing: 0.5,
                        ),
                      ),
                    ],
                  ),
                ),
                Text(
                  '$currSym${fare.toStringAsFixed(0)}',
                  style: const TextStyle(
                    color: AppColors.success,
                    fontSize: 22,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ],
            ),

            // Live Driver Request Waiting Time Badge
            if (remainingSecs > 0) ...[
              Container(
                margin: const EdgeInsets.only(top: 8, bottom: 4),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: remainingSecs <= 30 ? Colors.red.withOpacity(0.18) : Colors.amber.withOpacity(0.12),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(
                    color: remainingSecs <= 30 ? Colors.redAccent : Colors.amber.withOpacity(0.4),
                    width: 1,
                  ),
                ),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Icon(
                      Icons.timer_outlined,
                      size: 15,
                      color: remainingSecs <= 30 ? Colors.redAccent : Colors.amber,
                    ),
                    const SizedBox(width: 6),
                    Text(
                      'Waiting Time: ${(remainingSecs ~/ 60).toString().padLeft(2, '0')}:${(remainingSecs % 60).toString().padLeft(2, '0')} remaining',
                      style: TextStyle(
                        color: remainingSecs <= 30 ? Colors.redAccent : Colors.amber,
                        fontSize: 12,
                        fontWeight: FontWeight.w700,
                        fontFamily: 'monospace',
                      ),
                    ),
                  ],
                ),
              ),
            ],

            // Unified Payment Method Badge
            Builder(builder: (_) {
              final rawMethod = (job['payment_method'] ?? job['payment']?['method'] ?? 'cash').toString().toLowerCase();
              String payName = 'Cash Direct Pay';
              String payDesc = 'Collect physical cash upon destination';
              Color payColor = const Color(0xFF10B981);
              IconData payIcon = Icons.payments_rounded;

              if (rawMethod.contains('stripe') || rawMethod.contains('card')) {
                payName = 'Stripe (Cards & Apple Pay)';
                payDesc = 'Prepaid online • No cash collection';
                payColor = const Color(0xFF6366F1);
                payIcon = Icons.credit_card_rounded;
              } else if (rawMethod.contains('momo')) {
                payName = 'MoMo Pay';
                payDesc = 'Prepaid Mobile Money prompt';
                payColor = const Color(0xFFFFCC00);
                payIcon = Icons.phone_android_rounded;
              } else if (rawMethod.contains('wallet')) {
                payName = 'RideMyCars Wallet';
                payDesc = 'Prepaid via In-App Wallet';
                payColor = const Color(0xFFF59E0B);
                payIcon = Icons.account_balance_wallet_rounded;
              }

              return Container(
                margin: const EdgeInsets.only(top: 8, bottom: 4),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: payColor.withOpacity(0.12),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: payColor.withOpacity(0.35)),
                ),
                child: Row(
                  children: [
                    Icon(payIcon, size: 16, color: payColor),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        '$payName • $payDesc',
                        style: TextStyle(
                          color: payColor,
                          fontSize: 11,
                          fontWeight: FontWeight.bold,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                  ],
                ),
              );
            }),

            // Requested Date & Time Badge
            Builder(builder: (_) {
              final rawCreated = job['created_at'];
              final reqFormatted = job['request_time_formatted'];
              final reqHuman = job['request_time_human'];
              String displayTime = 'Recent';
              if (reqFormatted != null && reqFormatted.toString().isNotEmpty) {
                displayTime = reqFormatted.toString();
              } else if (rawCreated != null && rawCreated.toString().isNotEmpty) {
                try {
                  final dt = DateTime.parse(rawCreated.toString()).toLocal();
                  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                  final m = months[dt.month - 1];
                  final d = dt.day.toString().padLeft(2, '0');
                  final y = dt.year;
                  final hour = dt.hour % 12 == 0 ? 12 : dt.hour % 12;
                  final min = dt.minute.toString().padLeft(2, '0');
                  final ampm = dt.hour >= 12 ? 'PM' : 'AM';
                  displayTime = '$d $m $y • $hour:$min $ampm';
                } catch (_) {
                  displayTime = rawCreated.toString();
                }
              }

              final pickupDate = job['pickup_date']?.toString();
              final pickupTime = job['pickup_time']?.toString();
              final hasScheduled = (pickupDate != null && pickupDate.isNotEmpty && pickupDate != 'null') ||
                  (pickupTime != null && pickupTime.isNotEmpty && pickupTime != 'null');

              return Container(
                margin: const EdgeInsets.only(top: 8, bottom: 2),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: Colors.white.withOpacity(0.04),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: Colors.white10),
                ),
                child: Row(
                  children: [
                    const Icon(Icons.schedule_rounded, color: AppColors.primary, size: 14),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        'Requested: $displayTime${reqHuman != null ? ' ($reqHuman)' : ''}',
                        style: const TextStyle(
                          color: AppColors.textLight,
                          fontSize: 11.5,
                          fontWeight: FontWeight.w600,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                    if (hasScheduled) ...[
                      const SizedBox(width: 6),
                      Text(
                        '• Pickup: ${pickupDate ?? ''} ${pickupTime ?? ''}'.trim(),
                        style: const TextStyle(
                          color: Colors.amber,
                          fontSize: 10.5,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ],
                ),
              );
            }),

            const SizedBox(height: 12),

            // Customer Details Row
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              decoration: BoxDecoration(
                color: AppColors.backgroundDark.withOpacity(0.6),
                borderRadius: BorderRadius.circular(12),
                border: Border.all(color: Colors.white10),
              ),
              child: Row(
                children: [
                  const Icon(Icons.person_rounded, color: AppColors.primary, size: 18),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Customer: $customerName',
                          style: const TextStyle(
                            color: AppColors.textLight,
                            fontSize: 14,
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        if (customerPhone != null && customerPhone.toString().isNotEmpty)
                          Text(
                            customerPhone.toString(),
                            style: const TextStyle(
                              color: AppColors.textMuted,
                              fontSize: 12,
                            ),
                          ),
                      ],
                    ),
                  ),
                  if (customerPhone != null && customerPhone.toString().isNotEmpty)
                    ElevatedButton.icon(
                      onPressed: () => _callPhone(customerPhone.toString()),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: AppColors.success,
                        foregroundColor: Colors.white,
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                        minimumSize: Size.zero,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                      ),
                      icon: const Icon(Icons.phone_rounded, size: 13),
                      label: const Text('Call', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 11)),
                    ),
                ],
              ),
            ),

            // POC Details Row (if available)
            if (hasPoc) ...[
              const SizedBox(height: 8),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                decoration: BoxDecoration(
                  color: Colors.amber.withOpacity(0.08),
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: Colors.amber.withOpacity(0.25)),
                ),
                child: Row(
                  children: [
                    const Icon(Icons.badge_rounded, color: Colors.amber, size: 18),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text(
                            'PASSENGER / POC',
                            style: TextStyle(color: Colors.amber, fontSize: 9, fontWeight: FontWeight.w900, letterSpacing: 0.5),
                          ),
                          Text(
                            pocName.toString(),
                            style: const TextStyle(
                              color: AppColors.textLight,
                              fontSize: 13,
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                          if (pocPhone != null && pocPhone.toString().isNotEmpty)
                            Text(
                              pocPhone.toString(),
                              style: const TextStyle(
                                color: AppColors.textMuted,
                                fontSize: 11,
                              ),
                            ),
                        ],
                      ),
                    ),
                    if (pocPhone != null && pocPhone.toString().isNotEmpty)
                      ElevatedButton.icon(
                        onPressed: () => _callPhone(pocPhone.toString()),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: Colors.amber.shade700,
                          foregroundColor: Colors.white,
                          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                          minimumSize: Size.zero,
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                        ),
                        icon: const Icon(Icons.phone_rounded, size: 13),
                        label: const Text('Call POC', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 11)),
                      ),
                  ],
                ),
              ),
            ],
            const SizedBox(height: 10),

            // Request Date & Time Row
            if (job['request_time_formatted'] != null || job['created_at'] != null) ...[
              Container(
                margin: const EdgeInsets.only(bottom: 10),
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                decoration: BoxDecoration(
                  color: AppColors.backgroundDark.withOpacity(0.6),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: Colors.white10),
                ),
                child: Row(
                  children: [
                    const Icon(Icons.schedule_rounded, color: AppColors.primary, size: 14),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Text(
                        'Requested: ${job['request_time_formatted'] ?? job['created_at']}${job['request_time_human'] != null ? ' (${job['request_time_human']})' : ''}',
                        style: const TextStyle(
                          color: AppColors.textLight,
                          fontSize: 11,
                          fontWeight: FontWeight.w600,
                        ),
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                  ],
                ),
              ),
            ],

            // Locations Card
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: AppColors.backgroundDark,
                borderRadius: BorderRadius.circular(14),
              ),
              child: Column(
                children: [
                  Row(
                    children: [
                      const Icon(Icons.circle, color: AppColors.success, size: 10),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          pickup,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12, fontWeight: FontWeight.w600),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ],
                  ),
                  if (dropoff.isNotEmpty) ...[
                    const Padding(
                      padding: EdgeInsets.only(left: 4),
                      child: Align(
                        alignment: Alignment.centerLeft,
                        child: SizedBox(height: 10, child: VerticalDivider(color: Colors.white24)),
                      ),
                    ),
                    Row(
                      children: [
                        const Icon(Icons.location_on_rounded, color: AppColors.danger, size: 12),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            dropoff,
                            style: const TextStyle(color: AppColors.textLight, fontSize: 12, fontWeight: FontWeight.w600),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                      ],
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 14),

            // Tap hint
            Container(
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
              decoration: BoxDecoration(
                color: Colors.white.withOpacity(0.04),
                borderRadius: BorderRadius.circular(8),
              ),
              child: const Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  Icon(Icons.touch_app_rounded, color: AppColors.textMuted, size: 14),
                  SizedBox(width: 6),
                  Text(
                    'Tap card for full details & route preview',
                    style: TextStyle(color: AppColors.textMuted, fontSize: 11, fontWeight: FontWeight.w600),
                  ),
                ],
              ),
            ),

            // Action Buttons Row: Accept & Decline
            Row(
              children: [
                Expanded(
                  flex: 3,
                  child: ElevatedButton.icon(
                    onPressed: () async {
                      final deliveryIdVal = int.tryParse((job['package_delivery_id'] ?? job['delivery_id'] ?? '').toString());
                      final bookingIdVal = int.tryParse((job['driver_booking_id'] ?? job['booking_id'] ?? '').toString());
                      final rideIdVal = int.tryParse((job['ride_id'] ?? ((deliveryIdVal == null && bookingIdVal == null) ? job['id'] : '') ?? '').toString());
                      final ok = await driver.respondToRequest(
                        job['assignment_id'] ?? job['id'],
                        'accept',
                        rideId: rideIdVal,
                        deliveryId: deliveryIdVal,
                        bookingId: bookingIdVal,
                        jobData: job,
                      );
                      if (ok && context.mounted) {
                        if (isBackup || driver.lastAssignmentResponse?['reserved'] == true) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            const SnackBar(
                              content: Text('✓ Reserved as Backup Chauffeur! Awaiting customer confirmation.'),
                              backgroundColor: Colors.amber,
                              duration: Duration(seconds: 5),
                            ),
                          );
                        } else {
                          final isQueued = driver.lastAssignmentResponse?['is_queued'] == true ||
                              driver.activeRides.length > 1;

                          if (isQueued) {
                            ScaffoldMessenger.of(context).showSnackBar(
                              const SnackBar(
                                content: Text('✓ Additional Ride Accepted! Queued as your next trip after current dropoff.'),
                                backgroundColor: AppColors.success,
                                duration: Duration(seconds: 4),
                              ),
                            );
                          } else {
                            final acceptedRide = driver.lastAcceptedRide ??
                                driver.lastAssignmentResponse?['ride'] ??
                                driver.lastAssignmentResponse?['delivery'] ??
                                (driver.activeRides.isNotEmpty ? driver.activeRides.first : job);

                            Navigator.push(
                              context,
                              MaterialPageRoute(
                                builder: (_) => ActiveTripScreen(ride: Map<String, dynamic>.from(acceptedRide)),
                              ),
                            );

                            ScaffoldMessenger.of(context).showSnackBar(
                              const SnackBar(
                                content: Text('✓ Ride Accepted! Opening navigation.'),
                                backgroundColor: AppColors.success,
                                duration: Duration(seconds: 3),
                              ),
                            );
                          }
                        }
                      } else if (!ok && context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          SnackBar(
                            content: Text(driver.errorMessage ?? 'Could not accept ride. It may have expired or been assigned.'),
                            backgroundColor: AppColors.danger,
                          ),
                        );
                      }
                    },
                    style: ElevatedButton.styleFrom(
                      backgroundColor: isBackup ? Colors.amber.shade700 : AppColors.success,
                      foregroundColor: Colors.white,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      padding: const EdgeInsets.symmetric(vertical: 12),
                    ),
                    icon: Icon(isBackup ? Icons.shield_rounded : Icons.check_circle_rounded, size: 18),
                    label: Text(
                      isBackup ? 'Reserve as Backup ($currSym${fare.toStringAsFixed(0)})' : 'Accept & Earn $currSym${fare.toStringAsFixed(0)}',
                      style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13),
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  flex: 1,
                  child: OutlinedButton(
                    onPressed: () async {
                      final deliveryIdVal = int.tryParse((job['package_delivery_id'] ?? job['delivery_id'] ?? '').toString());
                      final bookingIdVal = int.tryParse((job['driver_booking_id'] ?? job['booking_id'] ?? '').toString());
                      final rideIdVal = int.tryParse((job['ride_id'] ?? ((deliveryIdVal == null && bookingIdVal == null) ? job['id'] : '') ?? '').toString());
                      await driver.respondToRequest(
                        job['assignment_id'] ?? job['id'],
                        'reject',
                        rideId: rideIdVal,
                        deliveryId: deliveryIdVal,
                        bookingId: bookingIdVal,
                      );
                      if (context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          const SnackBar(
                            content: Text('Job declined.'),
                            duration: Duration(seconds: 2),
                          ),
                        );
                      }
                    },
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.danger,
                      side: BorderSide(color: AppColors.danger.withOpacity(0.4)),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      padding: const EdgeInsets.symmetric(vertical: 12),
                    ),
                    child: const Text('Decline', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 12)),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    ),
  ),
);
  }

  Widget _buildEarningTile(String label, String value, Color color) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: Colors.white.withOpacity(0.06)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            label,
            style: const TextStyle(
              color: AppColors.textMuted,
              fontSize: 10,
              fontWeight: FontWeight.w800,
              letterSpacing: 0.5,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            value,
            style: TextStyle(
              color: color,
              fontSize: 22,
              fontWeight: FontWeight.w900,
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildDrawer(BuildContext context, AuthProvider auth) {
    return Drawer(
      backgroundColor: AppColors.surfaceDark,
      child: SafeArea(
        child: Column(
          children: [
            // Driver Profile Header
            Padding(
              padding: const EdgeInsets.all(20.0),
              child: Row(
                children: [
                  CircleAvatar(
                    radius: 26,
                    backgroundColor: AppColors.primary,
                    backgroundImage: (auth.avatarUrl != null && auth.avatarUrl!.isNotEmpty)
                        ? NetworkImage(auth.avatarUrl!)
                        : null,
                    child: (auth.avatarUrl == null || auth.avatarUrl!.isEmpty)
                        ? Text(
                            (auth.userName ?? 'D').trim().isNotEmpty
                                ? (auth.userName ?? 'D').trim()[0].toUpperCase()
                                : 'D',
                            style: const TextStyle(
                              color: AppColors.backgroundDark,
                              fontWeight: FontWeight.bold,
                              fontSize: 20,
                            ),
                          )
                        : null,
                  ),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          auth.userName ?? 'Sipho Ndlovu',
                          style: const TextStyle(
                            color: AppColors.textLight,
                            fontWeight: FontWeight.bold,
                            fontSize: 16,
                          ),
                        ),
                        Text(
                          auth.userEmail ?? '',
                          style: const TextStyle(color: AppColors.textMuted, fontSize: 12),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            const Divider(color: Colors.white10, height: 1),

            // Quick Action Buttons (Dashboard, Earnings, Help)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 10),
              child: Row(
                children: [
                  Expanded(
                    child: _buildDrawerActionBtn(
                      icon: Icons.dashboard_rounded,
                      label: 'Dashboard',
                      onTap: () => Navigator.pop(context),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: _buildDrawerActionBtn(
                      icon: Icons.monetization_on_outlined,
                      label: 'Earnings',
                      onTap: () {
                        Navigator.pop(context);
                        Navigator.push(context, MaterialPageRoute(builder: (_) => const DriverEarningsScreen()));
                      },
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: _buildDrawerActionBtn(
                      icon: Icons.help_outline_rounded,
                      label: 'Help',
                      onTap: () {
                        Navigator.pop(context);
                        Navigator.push(context, MaterialPageRoute(builder: (_) => const HelpSupportScreen()));
                      },
                    ),
                  ),
                ],
              ),
            ),

            const Divider(color: Colors.white10, height: 1),

            // Navigation List
            Expanded(
              child: ListView(
                padding: const EdgeInsets.symmetric(vertical: 6),
                children: [
                  ListTile(
                    leading: const Icon(Icons.dashboard_rounded, color: AppColors.primary),
                    title: const Text('Driver Dashboard', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () => Navigator.pop(context),
                  ),
                  ListTile(
                    leading: const Icon(Icons.directions_car_filled_rounded, color: AppColors.info),
                    title: const Text('Ride History / My Trips', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const DriverTripsScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.person_outline_rounded, color: AppColors.purple),
                    title: const Text('Manage Account & Profile', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const ManageAccountScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.verified_user_rounded, color: AppColors.primary),
                    title: const Text('Verification Documents', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    subtitle: const Text('Vehicle Certs, ID Card & License', style: TextStyle(color: AppColors.textMuted, fontSize: 11)),
                    trailing: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: AppColors.primary.withOpacity(0.18),
                        borderRadius: BorderRadius.circular(6),
                        border: Border.all(color: AppColors.primary.withOpacity(0.4)),
                      ),
                      child: const Text('VERIFY', style: TextStyle(color: AppColors.primary, fontSize: 10, fontWeight: FontWeight.w900)),
                    ),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const VerificationDocumentsScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.account_balance_wallet_rounded, color: AppColors.success),
                    title: const Text('Earnings & Payouts', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const DriverEarningsScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.card_giftcard_rounded, color: AppColors.warning),
                    title: const Text('Incentive Program', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    trailing: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: AppColors.primary.withOpacity(0.15),
                        borderRadius: BorderRadius.circular(6),
                      ),
                      child: const Text('BONUS', style: TextStyle(color: AppColors.primary, fontSize: 10, fontWeight: FontWeight.w900)),
                    ),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const IncentivesScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.share_rounded, color: AppColors.primary),
                    title: const Text('Refer & Earn / Referral Code', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    subtitle: const Text('Invite drivers or riders & earn bonus cash', style: TextStyle(color: AppColors.textMuted, fontSize: 11)),
                    trailing: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: AppColors.primary.withOpacity(0.18),
                        borderRadius: BorderRadius.circular(6),
                        border: Border.all(color: AppColors.primary.withOpacity(0.4)),
                      ),
                      child: const Text('BONUS', style: TextStyle(color: AppColors.primary, fontSize: 10, fontWeight: FontWeight.w900)),
                    ),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const DriverReferralScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.notifications_rounded, color: AppColors.primary),
                    title: const Text('Notifications', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const NotificationsScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.emergency_rounded, color: AppColors.danger),
                    title: const Text('SOS (Emergency Contacts)', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    trailing: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: AppColors.danger.withOpacity(0.18),
                        borderRadius: BorderRadius.circular(6),
                      ),
                      child: const Text('SOS', style: TextStyle(color: AppColors.danger, fontSize: 10, fontWeight: FontWeight.w900)),
                    ),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const SosContactsScreen()));
                    },
                  ),
                  ListTile(
                    leading: const Icon(Icons.headset_mic_rounded, color: AppColors.info),
                    title: const Text('Driver Support & Safety', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600)),
                    onTap: () {
                      Navigator.pop(context);
                      Navigator.push(context, MaterialPageRoute(builder: (_) => const HelpSupportScreen()));
                    },
                  ),
                ],
              ),
            ),

            const Divider(color: Colors.white10, height: 1),
            ListTile(
              leading: const Icon(Icons.logout_rounded, color: AppColors.danger),
              title: const Text('Log Out', style: TextStyle(color: AppColors.danger, fontWeight: FontWeight.bold)),
              onTap: () => _handleLogout(context, auth),
            ),
            const SizedBox(height: 8),
          ],
        ),
      ),
    );
  }

  Widget _buildDrawerActionBtn({required IconData icon, required String label, required VoidCallback onTap}) {
    return GestureDetector(
      onTap: onTap,
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 10),
        decoration: BoxDecoration(
          color: AppColors.backgroundDark,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: Colors.white.withOpacity(0.06)),
        ),
        child: Column(
          children: [
            Icon(icon, color: AppColors.textLight, size: 20),
            const SizedBox(height: 4),
            Text(label, style: const TextStyle(color: AppColors.textLight, fontSize: 11, fontWeight: FontWeight.bold)),
          ],
        ),
      ),
    );
  }

  Future<void> _handleLogout(BuildContext drawerContext, AuthProvider auth) async {
    final confirm = await showDialog<bool>(
      context: drawerContext,
      barrierDismissible: true,
      builder: (ctx) => AlertDialog(
        backgroundColor: AppColors.surfaceDark,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
        title: const Row(
          children: [
            Icon(Icons.logout_rounded, color: AppColors.danger, size: 24),
            SizedBox(width: 10),
            Text('Log Out', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 18)),
          ],
        ),
        content: const Text(
          'Are you sure you want to log out of your driver account?',
          style: TextStyle(color: AppColors.textMuted, fontSize: 14),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Cancel', style: TextStyle(color: AppColors.textLight)),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.danger,
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: const Text('Log Out', style: TextStyle(fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );

    if (confirm != true || !mounted) return;

    // 1. Immediately cancel all driver polling, background loops, and ringtones
    try {
      final driver = Provider.of<DriverProvider>(context, listen: false);
      driver.stopDispatch();
    } catch (_) {}

    try {
      final notifs = Provider.of<NotificationProvider>(context, listen: false);
      notifs.stopPolling();
    } catch (_) {}

    SoundService.instance.stopRingtone();

    // 2. Perform logout in background so credentials and server token are cleanly invalidated
    auth.logout();

    // 3. Immediately transition to DriverLoginScreen and completely clear route stack
    if (mounted) {
      Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
        MaterialPageRoute(builder: (_) => const DriverLoginScreen()),
        (route) => false,
      );
    }
  }
}
