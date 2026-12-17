import 'dart:async';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../core/constants/api_constants.dart';
import '../../core/constants/app_colors.dart';
import '../../providers/country_provider.dart';
import '../../providers/ride_provider.dart';
import '../../widgets/trip_chat_sheet.dart';
import '../rides/my_rides_screen.dart';
import '../safety/widgets/sos_floating_button.dart';

class RideTrackingScreen extends StatefulWidget {
  final Map<String, dynamic> ride;

  const RideTrackingScreen({super.key, required this.ride});

  @override
  State<RideTrackingScreen> createState() => _RideTrackingScreenState();
}

class _RideTrackingScreenState extends State<RideTrackingScreen> {
  GoogleMapController? _mapController;
  int? _lastPromptedBackupDriverId;
  bool _isRespondingToBackup = false;
  Timer? _countdownTimer;
  int _remainingSeconds = 300;
  BitmapDescriptor? _carMarkerIcon;

  @override
  void initState() {
    super.initState();
    final initRem = widget.ride['remaining_seconds'];
    if (initRem != null) {
      _remainingSeconds = int.tryParse(initRem.toString()) ?? 300;
    }
    _loadCustomCarMarker();
    _startCountdownTimer();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      Provider.of<RideProvider>(context, listen: false).startActiveRidePolling();
    });
  }

  Future<void> _loadCustomCarMarker() async {
    try {
      final recorder = ui.PictureRecorder();
      final canvas = Canvas(recorder, const Rect.fromLTWH(0, 0, 96, 96));

      // Glow & border ring
      final glowPaint = Paint()
        ..color = const Color(0xFFF59E0B)
        ..style = PaintingStyle.stroke
        ..strokeWidth = 5.0;
      canvas.drawCircle(const Offset(48, 48), 44, glowPaint);

      // Dark background
      final bgPaint = Paint()..color = const Color(0xFF0F172A);
      canvas.drawCircle(const Offset(48, 48), 41, bgPaint);

      // Car icon text
      final textPainter = TextPainter(
        text: const TextSpan(text: '🚗', style: TextStyle(fontSize: 40)),
        textDirection: TextDirection.ltr,
      );
      textPainter.layout();
      textPainter.paint(canvas, Offset(48 - textPainter.width / 2, 48 - textPainter.height / 2));

      final picture = recorder.endRecording();
      final img = await picture.toImage(96, 96);
      final byteData = await img.toByteData(format: ui.ImageByteFormat.png);
      if (byteData != null && mounted) {
        setState(() {
          _carMarkerIcon = BitmapDescriptor.fromBytes(byteData.buffer.asUint8List());
        });
      }
    } catch (e) {
      debugPrint('Error generating custom car marker: $e');
    }
  }

  void _startCountdownTimer() {
    _countdownTimer?.cancel();
    _countdownTimer = Timer.periodic(const Duration(seconds: 1), (_) {
      final rideProv = Provider.of<RideProvider>(context, listen: false);
      final currentRide = rideProv.activeRide ?? widget.ride;
      final status = currentRide['status'] ?? 'pending';
      if (status == 'pending' && !_isUnpaidElectronic(currentRide)) {
        if (_remainingSeconds > 0) {
          if (mounted) {
            setState(() {
              _remainingSeconds--;
            });
          }
        } else {
          rideProv.fetchActiveRide();
        }
      }
    });
  }

  String _formatCountdown(int totalSeconds) {
    final s = totalSeconds < 0 ? 0 : totalSeconds;
    final minutes = s ~/ 60;
    final seconds = s % 60;
    return '${minutes.toString().padLeft(2, '0')}:${seconds.toString().padLeft(2, '0')}';
  }

  @override
  void dispose() {
    _countdownTimer?.cancel();
    _mapController?.dispose();
    super.dispose();
  }

  Future<void> _launchGoogleMaps() async {
    final rideProv = Provider.of<RideProvider>(context, listen: false);
    final currentRide = rideProv.activeRide ?? widget.ride;

    String origin = '';
    if (currentRide['pickup_lat'] != null && currentRide['pickup_lng'] != null && currentRide['pickup_lat'].toString() != '0') {
      origin = '${currentRide['pickup_lat']},${currentRide['pickup_lng']}';
    } else {
      origin = currentRide['pickup_location']?.toString() ?? '';
    }

    String destination = '';
    if (currentRide['dropoff_lat'] != null && currentRide['dropoff_lng'] != null && currentRide['dropoff_lat'].toString() != '0') {
      destination = '${currentRide['dropoff_lat']},${currentRide['dropoff_lng']}';
    } else {
      destination = currentRide['dropoff_location']?.toString() ?? '';
    }

    if (destination.isEmpty && origin.isEmpty) return;

    final uri = destination.isNotEmpty && origin.isNotEmpty
        ? Uri.parse(
            'https://www.google.com/maps/dir/?api=1&origin=${Uri.encodeComponent(origin)}&destination=${Uri.encodeComponent(destination)}&travelmode=driving',
          )
        : Uri.parse(
            'https://www.google.com/maps/dir/?api=1&destination=${Uri.encodeComponent(destination.isNotEmpty ? destination : origin)}&travelmode=driving',
          );

    if (await canLaunchUrl(uri)) {
      await launchUrl(uri, mode: LaunchMode.externalApplication);
    }
  }

  Future<void> _callDriver([String? overridePhone]) async {
    final rideProv = Provider.of<RideProvider>(context, listen: false);
    final currentRide = rideProv.activeRide ?? widget.ride;
    final phone = (overridePhone 
        ?? currentRide['driver']?['phone'] 
        ?? currentRide['driver_phone'] 
        ?? widget.ride['driver']?['phone'] 
        ?? widget.ride['driver_phone'] 
        ?? '+233598547966').toString().trim();
    if (phone.isNotEmpty) {
      final clean = phone.replaceAll(RegExp(r'[^0-9+]'), '');
      final uri = Uri.parse('tel:$clean');
      try {
        bool launched = false;
        if (await canLaunchUrl(uri)) {
          launched = await launchUrl(uri, mode: LaunchMode.externalApplication);
        }
        if (!launched) {
          launched = await launchUrl(uri);
        }
        if (!launched) {
          throw Exception('Dialer not handled');
        }
      } catch (_) {
        await Clipboard.setData(ClipboardData(text: clean));
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text('✓ Driver phone $clean copied to clipboard'), backgroundColor: AppColors.success),
          );
        }
      }
    }
  }

  Future<void> _emailDriver([String? overrideEmail]) async {
    final rideProv = Provider.of<RideProvider>(context, listen: false);
    final currentRide = rideProv.activeRide ?? widget.ride;
    final email = (overrideEmail 
        ?? currentRide['driver']?['email'] 
        ?? currentRide['driver_email'] 
        ?? widget.ride['driver']?['email'] 
        ?? widget.ride['driver_email'] 
        ?? 'dispatch@ridemycars.com').toString().trim();
    if (email.isNotEmpty) {
      final rideId = currentRide['id'] ?? widget.ride['id'] ?? '';
      final uri = Uri(
        scheme: 'mailto',
        path: email,
        queryParameters: {'subject': 'RideMyCars Ride #$rideId'},
      );
      try {
        bool launched = false;
        if (await canLaunchUrl(uri)) {
          launched = await launchUrl(uri, mode: LaunchMode.externalApplication);
        }
        if (!launched) {
          launched = await launchUrl(uri);
        }
        if (!launched) {
          throw Exception('Email app not handled');
        }
      } catch (_) {
        await Clipboard.setData(ClipboardData(text: email));
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text('✓ Driver email $email copied to clipboard'), backgroundColor: AppColors.primary),
          );
        }
      }
    }
  }

  Future<void> _whatsappDriver([String? overridePhone]) async {
    final rideProv = Provider.of<RideProvider>(context, listen: false);
    final currentRide = rideProv.activeRide ?? widget.ride;
    final rawPhone = (overridePhone 
        ?? currentRide['driver']?['phone'] 
        ?? currentRide['driver_phone'] 
        ?? widget.ride['driver']?['phone'] 
        ?? widget.ride['driver_phone'] 
        ?? '+233598547966').toString().trim();
    final clean = rawPhone.replaceAll(RegExp(r'[^0-9]'), '');
    final rideId = currentRide['id'] ?? widget.ride['id'] ?? '';
    final driverName = currentRide['driver']?['name'] ?? 'Driver';
    final text = Uri.encodeComponent('Hello $driverName, I am your passenger for RideMyCars ride #$rideId.');

    // 1. Try native WhatsApp scheme directly
    final nativeUri = Uri.parse('whatsapp://send?phone=$clean&text=$text');
    try {
      if (await canLaunchUrl(nativeUri)) {
        final ok = await launchUrl(nativeUri, mode: LaunchMode.externalApplication);
        if (ok) return;
      }
    } catch (_) {}

    // 2. Try universal wa.me link
    final waUri = Uri.parse('https://wa.me/$clean?text=$text');
    try {
      if (await canLaunchUrl(waUri)) {
        final ok = await launchUrl(waUri, mode: LaunchMode.externalApplication);
        if (ok) return;
      }
      final ok = await launchUrl(waUri, mode: LaunchMode.externalApplication);
      if (ok) return;
    } catch (_) {}

    // 3. Fallback: Copy to clipboard and notify user
    await Clipboard.setData(ClipboardData(text: rawPhone));
    if (mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('✓ Driver WhatsApp number $rawPhone copied to clipboard'),
          backgroundColor: const Color(0xFF25D366),
        ),
      );
    }
  }

  Widget _buildAvatar(String? photoUrl, String name) {
    if (photoUrl != null && photoUrl.isNotEmpty) {
      final fullUrl = photoUrl.startsWith('http') ? photoUrl : '${ApiConstants.storageBaseUrl}/$photoUrl';
      return ClipRRect(
        borderRadius: BorderRadius.circular(24),
        child: Image.network(
          fullUrl,
          width: 52,
          height: 52,
          fit: BoxFit.cover,
          errorBuilder: (_, __, ___) => _buildLetterAvatar(name),
        ),
      );
    }
    return _buildLetterAvatar(name);
  }

  Widget _buildLetterAvatar(String name) {
    return CircleAvatar(
      radius: 26,
      backgroundColor: AppColors.primary,
      child: Text(
        name.isNotEmpty ? name[0].toUpperCase() : 'D',
        style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 22),
      ),
    );
  }

  bool _showingCancelNotif = false;

  void _checkCancellationNotification(RideProvider rideProv) {
    final notif = rideProv.cancellationNotification;
    if (notif != null && !_showingCancelNotif) {
      _showingCancelNotif = true;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        final isCompleted = notif['type'] == 'ride_completed' || notif['title'] == 'Ride Completed';
        showDialog(
          context: context,
          barrierDismissible: false,
          builder: (_) => AlertDialog(
            backgroundColor: AppColors.surfaceDark,
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
            title: Row(
              children: [
                Icon(
                  isCompleted ? Icons.check_circle_rounded : Icons.cancel_rounded,
                  color: isCompleted ? AppColors.success : AppColors.danger,
                  size: 28,
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    isCompleted ? 'Ride Completed' : (notif['title']?.toString() ?? 'Ride Canceled'),
                    style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 17),
                  ),
                ),
              ],
            ),
            content: Text(
              notif['message']?.toString() ?? (isCompleted ? 'Your trip has ended successfully. Thank you for riding with RideMyCars!' : 'Ride Canceled'),
              style: const TextStyle(color: AppColors.textMuted, fontSize: 14, height: 1.4),
            ),
            actions: [
              ElevatedButton(
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.primary,
                  foregroundColor: Colors.black,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                  padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 10),
                ),
                onPressed: () {
                  rideProv.clearCancellationNotification();
                  Navigator.pop(context); // dismiss dialog
                  Navigator.pop(context); // back to home screen
                },
                child: const Text('Back to Home', style: TextStyle(fontWeight: FontWeight.w900)),
              ),
            ],
          ),
        );
      });
    }
  }

  Future<void> _confirmAndCancelRide(BuildContext context, dynamic rawRideId) async {
    final rideId = int.tryParse(rawRideId?.toString() ?? '0') ?? 0;
    if (rideId <= 0) return;

    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        backgroundColor: AppColors.surfaceDark,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        title: const Text('Cancel Ride Request?', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold)),
        content: const Text(
          'Are you sure you want to cancel this ride request? Drivers will be notified immediately.',
          style: TextStyle(color: AppColors.textMuted),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Keep Ride', style: TextStyle(color: AppColors.textLight)),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.danger,
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
            ),
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Yes, Cancel', style: TextStyle(fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );

    if (ok == true && context.mounted) {
      final rideProv = Provider.of<RideProvider>(context, listen: false);
      final cancelled = await rideProv.cancelRide(rideId);
      if (context.mounted) {
        if (cancelled) {
          Navigator.pop(context); // back to home
        } else {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text('Could not cancel ride right now. Please retry.'),
              backgroundColor: AppColors.danger,
            ),
          );
        }
      }
    }
  }

  void _fitRouteBounds(double? pLat, double? pLng, double? dLat, double? dLng, double? drvLat, double? drvLng) {
    if (_mapController == null) return;
    final points = <LatLng>[
      if (pLat != null && pLng != null) LatLng(pLat, pLng),
      if (dLat != null && dLng != null) LatLng(dLat, dLng),
      if (drvLat != null && drvLng != null) LatLng(drvLat, drvLng),
    ];
    if (points.isEmpty) return;
    if (points.length == 1) {
      _mapController?.animateCamera(CameraUpdate.newLatLngZoom(points.first, 15));
      return;
    }

    double minLat = points.first.latitude;
    double maxLat = points.first.latitude;
    double minLng = points.first.longitude;
    double maxLng = points.first.longitude;

    for (final p in points) {
      if (p.latitude < minLat) minLat = p.latitude;
      if (p.latitude > maxLat) maxLat = p.latitude;
      if (p.longitude < minLng) minLng = p.longitude;
      if (p.longitude > maxLng) maxLng = p.longitude;
    }

    _mapController?.animateCamera(
      CameraUpdate.newLatLngBounds(
        LatLngBounds(
          southwest: LatLng(minLat, minLng),
          northeast: LatLng(maxLat, maxLng),
        ),
        80.0,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final rideProv = Provider.of<RideProvider>(context);
    final currentRide = rideProv.activeRide ?? widget.ride;

    _checkCancellationNotification(rideProv);
    _checkAndShowBackupModal(currentRide);

    final countryProv = Provider.of<CountryProvider>(context);
    final status = currentRide['status'] ?? 'pending';
    final fare = currentRide['fare'] != null ? double.tryParse(currentRide['fare'].toString()) ?? 0.0 : 0.0;
    final currSym = (currentRide['currency_symbol'] != null && currentRide['currency_symbol'].toString().isNotEmpty)
        ? currentRide['currency_symbol'].toString()
        : (currentRide['currency'] == 'INR' ? '₹' : countryProv.currencySymbol);
    final driver = currentRide['driver'];
    final pickup = currentRide['pickup_location'] ?? 'Pickup';
    final dropoff = currentRide['dropoff_location'] ?? 'Destination';

    final pickupLat = currentRide['pickup_lat'] != null ? double.tryParse(currentRide['pickup_lat'].toString()) : null;
    final pickupLng = currentRide['pickup_lng'] != null ? double.tryParse(currentRide['pickup_lng'].toString()) : null;
    final dropoffLat = currentRide['dropoff_lat'] != null ? double.tryParse(currentRide['dropoff_lat'].toString()) : null;
    final dropoffLng = currentRide['dropoff_lng'] != null ? double.tryParse(currentRide['dropoff_lng'].toString()) : null;
    final driverLat = driver?['current_lat'] != null
        ? double.tryParse(driver['current_lat'].toString())
        : (currentRide['driver_lat'] != null ? double.tryParse(currentRide['driver_lat'].toString()) : null);
    final driverLng = driver?['current_lng'] != null
        ? double.tryParse(driver['current_lng'].toString())
        : (currentRide['driver_lng'] != null ? double.tryParse(currentRide['driver_lng'].toString()) : null);

    // Live ETA and Real-Time Driver Movement Data
    final liveEta = currentRide['live_eta'] is Map ? Map<String, dynamic>.from(currentRide['live_eta']) : null;
    final etaMinutes = liveEta?['eta_minutes'] ?? currentRide['eta_minutes'];
    final etaArrivalTime = liveEta?['eta_arrival_time'] ?? currentRide['eta_arrival_time'];
    final etaDistanceText = liveEta?['distance_text'] ?? currentRide['eta_distance_text'];
    final badgeTitle = liveEta?['badge_title'] ?? currentRide['badge_title'];
    final badgeSubtitle = liveEta?['badge_subtitle'] ?? currentRide['badge_subtitle'];

    final initialPos = LatLng(pickupLat ?? 28.6448, pickupLng ?? 77.2167);

    // In-app live connected route polyline
    final polylines = <Polyline>{
      if (driverLat != null && driverLng != null && pickupLat != null && pickupLng != null && (status == 'accepted' || status == 'en_route'))
        Polyline(
          polylineId: const PolylineId('driver_to_pickup'),
          points: [LatLng(driverLat, driverLng), LatLng(pickupLat, pickupLng)],
          color: AppColors.success,
          width: 5,
          patterns: [PatternItem.dash(18), PatternItem.gap(8)],
        ),
      if (driverLat != null && driverLng != null && dropoffLat != null && dropoffLng != null && status == 'in_progress')
        Polyline(
          polylineId: const PolylineId('driver_to_dropoff'),
          points: [LatLng(driverLat, driverLng), LatLng(dropoffLat, dropoffLng)],
          color: const Color(0xFFF59E0B),
          width: 5,
        )
      else if (pickupLat != null && pickupLng != null && dropoffLat != null && dropoffLng != null)
        Polyline(
          polylineId: const PolylineId('trip_route'),
          points: [
            LatLng(pickupLat, pickupLng),
            LatLng(dropoffLat, dropoffLng),
          ],
          color: AppColors.primary,
          width: 5,
        ),
    };

    final topInset = MediaQuery.of(context).padding.top;
    final screenHeight = MediaQuery.of(context).size.height;
    final isActiveTripStage = ['accepted', 'en_route', 'arrived', 'in_progress'].contains(status);

    // Keep countdown timer synced with server remaining_seconds on poll updates
    final polledRem = int.tryParse(currentRide['remaining_seconds']?.toString() ?? '');
    if (status == 'pending' && polledRem != null && (polledRem - _remainingSeconds).abs() > 5) {
      _remainingSeconds = polledRem;
    }

    return Scaffold(
      backgroundColor: AppColors.backgroundDark,
      body: Stack(
        children: [
          // Google Map with proper padding so markers, route polyline & driver car are ALWAYS visible above the sheet
          GoogleMap(
            initialCameraPosition: CameraPosition(target: initialPos, zoom: 14.0),
            padding: EdgeInsets.only(
              top: topInset + (isActiveTripStage ? 138.0 : 68.0),
              bottom: screenHeight * 0.44,
            ),
            myLocationEnabled: true,
            myLocationButtonEnabled: false,
            zoomControlsEnabled: false,
            polylines: polylines,
            onMapCreated: (controller) {
              _mapController = controller;
              _fitRouteBounds(pickupLat, pickupLng, dropoffLat, dropoffLng, driverLat, driverLng);
            },
            markers: {
              if (pickupLat != null && pickupLng != null)
                Marker(
                  markerId: const MarkerId('pickup'),
                  position: LatLng(pickupLat, pickupLng),
                  icon: BitmapDescriptor.defaultMarkerWithHue(BitmapDescriptor.hueGreen),
                  infoWindow: InfoWindow(title: 'Pickup Location', snippet: pickup),
                ),
              if (dropoffLat != null && dropoffLng != null)
                Marker(
                  markerId: const MarkerId('dropoff'),
                  position: LatLng(dropoffLat, dropoffLng),
                  icon: BitmapDescriptor.defaultMarkerWithHue(BitmapDescriptor.hueRed),
                  infoWindow: InfoWindow(title: 'Dropoff Destination', snippet: dropoff),
                ),
              if (driverLat != null && driverLng != null)
                Marker(
                  markerId: const MarkerId('driver'),
                  position: LatLng(driverLat, driverLng),
                  icon: _carMarkerIcon ?? BitmapDescriptor.defaultMarkerWithHue(BitmapDescriptor.hueOrange),
                  infoWindow: InfoWindow(
                    title: driver?['name'] ?? 'Driver Live GPS',
                    snippet: status == 'in_progress'
                        ? 'Heading to Destination${etaMinutes != null ? " • ~$etaMinutes mins ($etaArrivalTime)" : ""}'
                        : 'Driving to Pickup${etaMinutes != null ? " • ~$etaMinutes mins ($etaArrivalTime)" : ""}',
                  ),
                ),
            },
          ),

          // Header Overlay with prominent Home Navigation & Quick Cancel
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16.0, vertical: 8.0),
              child: Row(
                children: [
                  // Prominent Home Button
                  InkWell(
                    onTap: () => Navigator.pop(context),
                    borderRadius: BorderRadius.circular(20),
                    child: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                      decoration: BoxDecoration(
                        color: AppColors.surfaceDark,
                        borderRadius: BorderRadius.circular(20),
                        border: Border.all(color: Colors.white24),
                        boxShadow: const [BoxShadow(color: Colors.black45, blurRadius: 6)],
                      ),
                      child: const Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(Icons.home_rounded, color: AppColors.primary, size: 20),
                          SizedBox(width: 6),
                          Text(
                            'Home',
                            style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 13),
                          ),
                        ],
                      ),
                    ),
                  ),
                  const Spacer(),
                  ElevatedButton.icon(
                    onPressed: _launchGoogleMaps,
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.success,
                      foregroundColor: Colors.white,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                      elevation: 6,
                    ),
                    icon: const Icon(Icons.navigation_rounded, size: 18),
                    label: const Text('Live Navigation', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                  ),
                ],
              ),
            ),
          ),

          // Floating Real-Time Driver Moving ETA Badge (Top overlay, cleared below Home/Navigation row)
          if (isActiveTripStage)
            Positioned(
              top: topInset + 68,
              left: 16,
              right: 80,
              child: Container(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                decoration: BoxDecoration(
                  color: AppColors.surfaceDark.withOpacity(0.96),
                  borderRadius: BorderRadius.circular(20),
                  border: Border.all(
                    color: status == 'in_progress'
                        ? const Color(0xFFF59E0B)
                        : (status == 'arrived' ? const Color(0xFF3B82F6) : AppColors.success),
                    width: 1.5,
                  ),
                  boxShadow: [
                    BoxShadow(
                      color: (status == 'in_progress' ? const Color(0xFFF59E0B) : AppColors.success).withOpacity(0.25),
                      blurRadius: 14,
                      offset: const Offset(0, 4),
                    ),
                  ],
                ),
                child: Row(
                  children: [
                    Container(
                      width: 40,
                      height: 40,
                      decoration: BoxDecoration(
                        color: (status == 'in_progress'
                                ? const Color(0xFFF59E0B)
                                : (status == 'arrived' ? const Color(0xFF3B82F6) : AppColors.success))
                            .withOpacity(0.2),
                        shape: BoxShape.circle,
                      ),
                      alignment: Alignment.center,
                      child: Text(
                        status == 'in_progress' ? '⚡' : (status == 'arrived' ? '📍' : '🚗'),
                        style: const TextStyle(fontSize: 20),
                      ),
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Row(
                            children: [
                              Text(
                                status == 'in_progress'
                                    ? 'DESTINATION ETA'
                                    : (status == 'arrived' ? 'DRIVER ARRIVED' : 'PICKUP ETA'),
                                style: TextStyle(
                                  fontSize: 10,
                                  fontWeight: FontWeight.w900,
                                  letterSpacing: 0.8,
                                  color: status == 'in_progress'
                                      ? const Color(0xFFF59E0B)
                                      : (status == 'arrived' ? const Color(0xFF60A5FA) : AppColors.success),
                                ),
                              ),
                              const SizedBox(width: 6),
                              Container(
                                width: 6,
                                height: 6,
                                decoration: BoxDecoration(
                                  color: status == 'in_progress' ? const Color(0xFFF59E0B) : AppColors.success,
                                  shape: BoxShape.circle,
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 2),
                          Text(
                            status == 'arrived'
                                ? 'Driver waiting at pickup'
                                : (etaMinutes != null
                                    ? 'Arriving in ~$etaMinutes mins${etaArrivalTime != null ? ' ($etaArrivalTime)' : ''}'
                                    : (status == 'in_progress' ? 'Heading to destination' : 'Driver on the way')),
                            style: const TextStyle(
                              color: Colors.white,
                              fontSize: 13,
                              fontWeight: FontWeight.bold,
                            ),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                          if (etaDistanceText != null && etaDistanceText.toString().isNotEmpty)
                            Text(
                              status == 'in_progress'
                                  ? '$etaDistanceText remaining to destination'
                                  : (status == 'arrived' ? 'Ready to board' : '$etaDistanceText away from pickup'),
                              style: TextStyle(
                                color: Colors.white.withOpacity(0.7),
                                fontSize: 11,
                              ),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ),

          // Map Corner SOS Emergency Button (Positioned safely below status bar & top bar on Android/iOS)
          Positioned(
            right: 16,
            top: topInset + (isActiveTripStage ? 142 : 76),
            child: SosFloatingButton(
              rideId: currentRide['id'] as int?,
              role: 'rider',
              assignedPhone: driver?['phone']?.toString() ?? currentRide['driver_phone']?.toString(),
              assignedName: driver?['name']?.toString() ?? currentRide['driver_name']?.toString() ?? 'Assigned Driver',
            ),
          ),

          // Draggable Bottom Sheet inside SafeArea(top: true) so it NEVER clips under Android status bar
          // and lets riders smoothly inspect map OR expand all driver progress & trip cards!
          SafeArea(
            top: true,
            bottom: false,
            child: DraggableScrollableSheet(
              initialChildSize: 0.44,
              minChildSize: 0.25,
              maxChildSize: 0.85,
              snap: true,
              snapSizes: const [0.25, 0.44, 0.85],
              builder: (context, scrollController) => Container(
                decoration: BoxDecoration(
                  color: AppColors.surfaceDark,
                  borderRadius: const BorderRadius.vertical(top: Radius.circular(28)),
                  boxShadow: [
                    BoxShadow(
                      color: Colors.black.withOpacity(0.55),
                      blurRadius: 30,
                      offset: const Offset(0, -10),
                    ),
                  ],
                ),
                child: SafeArea(
                  top: false,
                  bottom: true,
                  child: SingleChildScrollView(
                    controller: scrollController,
                    padding: const EdgeInsets.fromLTRB(18, 12, 18, 18),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Center(
                          child: Container(
                            width: 44,
                            height: 5,
                            margin: const EdgeInsets.only(bottom: 12),
                            decoration: BoxDecoration(
                              color: Colors.white30,
                              borderRadius: BorderRadius.circular(3),
                            ),
                          ),
                        ),
                        // Status Banner & Driver Waiting Countdown
                      Container(
                        padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 16),
                        decoration: BoxDecoration(
                          color: status == 'cancelled'
                              ? AppColors.danger.withOpacity(0.15)
                              : AppColors.primary.withOpacity(0.12),
                          borderRadius: BorderRadius.circular(16),
                          border: Border.all(
                            color: status == 'cancelled'
                                ? AppColors.danger.withOpacity(0.4)
                                : AppColors.primary.withOpacity(0.35),
                          ),
                        ),
                        child: Column(
                          children: [
                            Row(
                              children: [
                                Icon(
                                  status == 'cancelled' ? Icons.cancel_rounded : Icons.radar_rounded,
                                  color: status == 'cancelled' ? AppColors.danger : AppColors.primary,
                                  size: 20,
                                ),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Text(
                                    status == 'cancelled'
                                        ? (currentRide['cancellation_reason']?.toString() ?? 'Ride Canceled')
                                        : _statusDescription(status, driver?['name'], currentRide),
                                    style: TextStyle(
                                      color: status == 'cancelled' ? AppColors.danger : AppColors.primary,
                                      fontWeight: FontWeight.bold,
                                      fontSize: 13,
                                    ),
                                  ),
                                ),
                              ],
                            ),
                            if (status == 'cancelled' && (currentRide['payment_status'] == 'refunded' || currentRide['refund_status'] == 'refunded')) ...[
                              const SizedBox(height: 10),
                              Container(
                                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                                decoration: BoxDecoration(
                                  color: AppColors.success.withOpacity(0.15),
                                  borderRadius: BorderRadius.circular(12),
                                  border: Border.all(color: AppColors.success.withOpacity(0.4)),
                                ),
                                child: const Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    Icon(Icons.account_balance_wallet_rounded, color: AppColors.success, size: 16),
                                    SizedBox(width: 8),
                                    Flexible(
                                      child: Text(
                                        'Ride cancelled because no driver was available. Amount refunded to your wallet.',
                                        style: TextStyle(color: AppColors.success, fontSize: 12, fontWeight: FontWeight.bold),
                                        textAlign: TextAlign.center,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ],
                            if (status == 'pending' && !_isUnpaidElectronic(currentRide)) ...[
                              const SizedBox(height: 10),
                              Container(
                                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                                decoration: BoxDecoration(
                                  color: Colors.black38,
                                  borderRadius: BorderRadius.circular(12),
                                  border: Border.all(color: AppColors.primary.withOpacity(0.3)),
                                ),
                                child: Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    const Icon(Icons.timer_outlined, color: AppColors.primary, size: 18),
                                    const SizedBox(width: 8),
                                    const Text(
                                      'Driver Waiting Time: ',
                                      style: TextStyle(
                                        color: AppColors.textMuted,
                                        fontSize: 12,
                                        fontWeight: FontWeight.w600,
                                      ),
                                    ),
                                    Text(
                                      _formatCountdown(_remainingSeconds),
                                      style: const TextStyle(
                                        color: AppColors.primary,
                                        fontSize: 16,
                                        fontWeight: FontWeight.w900,
                                        fontFamily: 'monospace',
                                        letterSpacing: 1.2,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ] else if (status == 'pending' && _isUnpaidElectronic(currentRide)) ...[
                              const SizedBox(height: 10),
                              Container(
                                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                                decoration: BoxDecoration(
                                  color: Colors.amber.withOpacity(0.12),
                                  borderRadius: BorderRadius.circular(12),
                                  border: Border.all(color: Colors.amber.withOpacity(0.4)),
                                ),
                                child: const Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    Icon(Icons.payment_rounded, color: Colors.amber, size: 18),
                                    SizedBox(width: 8),
                                    Text(
                                      'Payment Hold / Confirmation Required',
                                      style: TextStyle(
                                        color: Colors.amber,
                                        fontSize: 12,
                                        fontWeight: FontWeight.w700,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                      const SizedBox(height: 16),

                      // Real-Time Moving Driver & ETA Hero Card (Stage 1 Pickup & Stage 2 Dropoff)
                      if (['accepted', 'en_route', 'arrived', 'in_progress'].contains(status)) ...[
                        _buildLiveTrackingEtaHeroCard(
                          currentRide: currentRide,
                          status: status,
                          etaMinutes: etaMinutes,
                          etaArrivalTime: etaArrivalTime,
                          etaDistanceText: etaDistanceText,
                          badgeTitle: badgeTitle,
                          badgeSubtitle: badgeSubtitle,
                          driverName: driver?['name'],
                        ),
                      ],

                      // 4-Digit Secure Ride PIN Verification Card (Issue 7: Automatically disappear once trip starts)
                      if (!['in_progress', 'started', 'completed', 'cancelled'].contains(status.toLowerCase()))
                        _buildSecurePinCard(currentRide, status),

                      // In-App Modal Card: Nearby Chauffeur Available
                      if (status == 'pending' && currentRide['backup_status'] == 'waiting' && currentRide['backup_driver'] != null) ...[
                        _buildBackupConfirmationCard(currentRide, currentRide['backup_driver']),
                        const SizedBox(height: 14),
                      ],

                      // Driver Details (if assigned)
                      if (driver != null) ...[
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                          decoration: BoxDecoration(
                            color: AppColors.backgroundDark,
                            borderRadius: BorderRadius.circular(18),
                            border: Border.all(color: Colors.white10),
                          ),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              // Top Row: Avatar + Driver Name & Rating + Prominent Fare
                              Row(
                                children: [
                                  _buildAvatar(driver['photo_url'] ?? driver['image_url'], driver['name'] ?? 'Driver'),
                                  const SizedBox(width: 12),
                                  Expanded(
                                    child: Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        Text(
                                          driver['name'] ?? 'Driver',
                                          style: const TextStyle(
                                            color: AppColors.textLight,
                                            fontWeight: FontWeight.bold,
                                            fontSize: 16,
                                          ),
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                        ),
                                        const SizedBox(height: 2),
                                        Row(
                                          children: [
                                            const Icon(Icons.star_rounded, color: AppColors.primary, size: 15),
                                            const SizedBox(width: 3),
                                            Text(
                                              '${driver['rating'] ?? 4.9} · ${driver['total_trips'] ?? 40} trips',
                                              style: const TextStyle(color: AppColors.textMuted, fontSize: 11),
                                            ),
                                          ],
                                        ),
                                      ],
                                    ),
                                  ),
                                  const SizedBox(width: 10),
                                  Text(
                                    '$currSym${fare.toStringAsFixed(0)}',
                                    style: const TextStyle(
                                      color: AppColors.success,
                                      fontWeight: FontWeight.w900,
                                      fontSize: 20,
                                    ),
                                  ),
                                ],
                              ),
                              // Bottom Row: Phone & Action Buttons (Call, WhatsApp, Email)
                              Builder(builder: (_) {
                                final phone = (driver['phone'] ?? currentRide['driver_phone'] ?? widget.ride['driver_phone'] ?? '+233598547966').toString();
                                final email = (driver['email'] ?? currentRide['driver_email'] ?? widget.ride['driver_email'] ?? 'dispatch@ridemycars.com').toString();

                                return Container(
                                  padding: const EdgeInsets.only(top: 10),
                                  margin: const EdgeInsets.only(top: 10),
                                  decoration: const BoxDecoration(
                                    border: Border(top: BorderSide(color: Colors.white10)),
                                  ),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.stretch,
                                    children: [
                                      Row(
                                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                        children: [
                                          InkWell(
                                            onTap: () => _callDriver(phone),
                                            borderRadius: BorderRadius.circular(8),
                                            child: Padding(
                                              padding: const EdgeInsets.symmetric(vertical: 2, horizontal: 2),
                                              child: Row(
                                                children: [
                                                  const Icon(Icons.phone_rounded, color: AppColors.primary, size: 14),
                                                  const SizedBox(width: 6),
                                                  Text(
                                                    phone,
                                                    style: const TextStyle(
                                                      color: AppColors.primary,
                                                      fontSize: 13,
                                                      fontWeight: FontWeight.w700,
                                                      letterSpacing: 0.3,
                                                      decoration: TextDecoration.underline,
                                                    ),
                                                  ),
                                                ],
                                              ),
                                            ),
                                          ),
                                          InkWell(
                                            onTap: () {
                                              Clipboard.setData(ClipboardData(text: phone));
                                              ScaffoldMessenger.of(context).showSnackBar(
                                                const SnackBar(content: Text('✓ Phone copied to clipboard!'), duration: Duration(seconds: 2)),
                                              );
                                            },
                                            child: const Padding(
                                              padding: EdgeInsets.all(4.0),
                                              child: Text(
                                                'Copy',
                                                style: TextStyle(color: AppColors.textMuted, fontSize: 11, fontWeight: FontWeight.bold),
                                              ),
                                            ),
                                          ),
                                        ],
                                      ),
                                      const SizedBox(height: 10),
                                      Row(
                                        children: [
                                          Expanded(
                                            child: ElevatedButton(
                                              onPressed: () {
                                                final rId = currentRide['id'] ?? widget.ride['id'] ?? 0;
                                                final dName = (driver['name'] ?? 'Driver').toString();
                                                TripChatSheet.show(
                                                  context,
                                                  tripType: 'ride',
                                                  tripId: rId,
                                                  peerName: dName,
                                                  senderRole: 'rider',
                                                );
                                              },
                                              style: ElevatedButton.styleFrom(
                                                backgroundColor: AppColors.primary,
                                                foregroundColor: Colors.black,
                                                padding: const EdgeInsets.symmetric(vertical: 9, horizontal: 4),
                                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                                elevation: 2,
                                                minimumSize: Size.zero,
                                                tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                              ),
                                              child: const FittedBox(
                                                fit: BoxFit.scaleDown,
                                                child: Row(
                                                  mainAxisSize: MainAxisSize.min,
                                                  children: [
                                                    Icon(Icons.forum_rounded, size: 13),
                                                    SizedBox(width: 4),
                                                    Text('Chat', maxLines: 1, softWrap: false, style: TextStyle(fontWeight: FontWeight.w800, fontSize: 11.5)),
                                                  ],
                                                ),
                                              ),
                                            ),
                                          ),
                                          const SizedBox(width: 6),
                                          Expanded(
                                            child: ElevatedButton(
                                              onPressed: () => _callDriver(phone),
                                              style: ElevatedButton.styleFrom(
                                                backgroundColor: AppColors.success,
                                                foregroundColor: Colors.white,
                                                padding: const EdgeInsets.symmetric(vertical: 9, horizontal: 4),
                                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                                elevation: 2,
                                                minimumSize: Size.zero,
                                                tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                              ),
                                              child: const FittedBox(
                                                fit: BoxFit.scaleDown,
                                                child: Row(
                                                  mainAxisSize: MainAxisSize.min,
                                                  children: [
                                                    Icon(Icons.call_rounded, size: 13),
                                                    SizedBox(width: 4),
                                                    Text('Call', maxLines: 1, softWrap: false, style: TextStyle(fontWeight: FontWeight.bold, fontSize: 11.5)),
                                                  ],
                                                ),
                                              ),
                                            ),
                                          ),
                                          const SizedBox(width: 6),
                                          Expanded(
                                            child: ElevatedButton(
                                              onPressed: () => _whatsappDriver(phone),
                                              style: ElevatedButton.styleFrom(
                                                backgroundColor: const Color(0xFF25D366),
                                                foregroundColor: Colors.white,
                                                padding: const EdgeInsets.symmetric(vertical: 9, horizontal: 4),
                                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                                elevation: 2,
                                                minimumSize: Size.zero,
                                                tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                              ),
                                              child: const FittedBox(
                                                fit: BoxFit.scaleDown,
                                                child: Row(
                                                  mainAxisSize: MainAxisSize.min,
                                                  children: [
                                                    Icon(Icons.chat_rounded, size: 13),
                                                    SizedBox(width: 4),
                                                    Text('WhatsApp', maxLines: 1, softWrap: false, style: TextStyle(fontWeight: FontWeight.bold, fontSize: 11.5)),
                                                  ],
                                                ),
                                              ),
                                            ),
                                          ),
                                          const SizedBox(width: 6),
                                          Expanded(
                                            child: ElevatedButton(
                                              onPressed: () => _emailDriver(email),
                                              style: ElevatedButton.styleFrom(
                                                backgroundColor: const Color(0xFF1E293B),
                                                foregroundColor: Colors.white,
                                                side: const BorderSide(color: Colors.white24),
                                                padding: const EdgeInsets.symmetric(vertical: 9, horizontal: 4),
                                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                                elevation: 2,
                                                minimumSize: Size.zero,
                                                tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                              ),
                                              child: const FittedBox(
                                                fit: BoxFit.scaleDown,
                                                child: Row(
                                                  mainAxisSize: MainAxisSize.min,
                                                  children: [
                                                    Icon(Icons.email_rounded, size: 13),
                                                    SizedBox(width: 4),
                                                    Text('Email', maxLines: 1, softWrap: false, style: TextStyle(fontWeight: FontWeight.bold, fontSize: 11.5)),
                                                  ],
                                                ),
                                              ),
                                            ),
                                          ),
                                        ],
                                      ),
                                    ],
                                  ),
                                );
                              }),
                            ],
                          ),
                        ),
                        const SizedBox(height: 12),
                      ],

                      // Passenger / POC Details (if booked for someone else)
                      if ((currentRide['poc_name'] != null && currentRide['poc_name'].toString().isNotEmpty) ||
                          (currentRide['is_for_someone_else'] == true && currentRide['passenger_name'] != null)) ...[
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                          decoration: BoxDecoration(
                            color: Colors.amber.withOpacity( 0.1),
                            borderRadius: BorderRadius.circular(14),
                            border: Border.all(color: Colors.amber.withOpacity( 0.3)),
                          ),
                          child: Row(
                            children: [
                              const Icon(Icons.person_pin_rounded, color: Colors.amber, size: 22),
                              const SizedBox(width: 10),
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    const Text(
                                      'PASSENGER / POC',
                                      style: TextStyle(color: Colors.amber, fontSize: 10, fontWeight: FontWeight.bold, letterSpacing: 0.5),
                                    ),
                                    Text(
                                      currentRide['poc_name'] ?? currentRide['passenger_name'] ?? 'Passenger',
                                      style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.bold),
                                    ),
                                    if ((currentRide['poc_phone'] ?? currentRide['passenger_phone']) != null)
                                      Text(
                                        (currentRide['poc_phone'] ?? currentRide['passenger_phone']).toString(),
                                        style: const TextStyle(color: AppColors.textMuted, fontSize: 11),
                                      ),
                                  ],
                                ),
                              ),
                              if ((currentRide['poc_phone'] ?? currentRide['passenger_phone']) != null)
                                IconButton(
                                  onPressed: () => _callDriver((currentRide['poc_phone'] ?? currentRide['passenger_phone']).toString()),
                                  style: IconButton.styleFrom(
                                    backgroundColor: Colors.amber.withOpacity( 0.2),
                                    foregroundColor: Colors.amber,
                                  ),
                                  icon: const Icon(Icons.phone_rounded, size: 18),
                                ),
                            ],
                          ),
                        ),
                        const SizedBox(height: 12),
                      ],

                      // Requested Date & Time Badge
                      Builder(builder: (_) {
                        final rawCreated = currentRide['created_at'];
                        final reqFormatted = currentRide['request_time_formatted'];
                        final reqHuman = currentRide['request_time_human'];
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

                        final pickupDate = currentRide['pickup_date']?.toString();
                        final pickupTime = currentRide['pickup_time']?.toString();
                        final hasScheduled = (pickupDate != null && pickupDate.isNotEmpty && pickupDate != 'null') ||
                            (pickupTime != null && pickupTime.isNotEmpty && pickupTime != 'null');

                        return Container(
                          margin: const EdgeInsets.only(bottom: 12),
                          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                          decoration: BoxDecoration(
                            color: Colors.white.withOpacity(0.04),
                            borderRadius: BorderRadius.circular(12),
                            border: Border.all(color: Colors.white10),
                          ),
                          child: Row(
                            children: [
                              const Icon(Icons.schedule_rounded, color: AppColors.primary, size: 15),
                              const SizedBox(width: 8),
                              Expanded(
                                child: Text(
                                  'Requested: $displayTime${reqHuman != null ? ' ($reqHuman)' : ''}',
                                  style: const TextStyle(
                                    color: AppColors.textLight,
                                    fontSize: 12,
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
                                    fontSize: 11,
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                              ],
                            ],
                          ),
                        );
                      }),

                      // Route Information
                      Container(
                        padding: const EdgeInsets.all(14),
                        decoration: BoxDecoration(
                          color: AppColors.backgroundDark,
                          borderRadius: BorderRadius.circular(16),
                        ),
                        child: Column(
                          children: [
                            Row(
                              children: [
                                const Icon(Icons.circle, color: AppColors.success, size: 12),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Text(
                                    pickup,
                                    style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.w600),
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              ],
                            ),
                            const Padding(
                              padding: EdgeInsets.only(left: 5),
                              child: Align(alignment: Alignment.centerLeft, child: SizedBox(height: 14, child: VerticalDivider(color: Colors.white24))),
                            ),
                            Row(
                              children: [
                                const Icon(Icons.location_on_rounded, color: AppColors.danger, size: 14),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Text(
                                    dropoff,
                                    style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.w600),
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 16),

                      // Cancel Button
                      if (status == 'pending' || status == 'accepted' || status == 'en_route' || status == 'arrived')
                        ElevatedButton.icon(
                          onPressed: () => _confirmAndCancelRide(context, currentRide['id']),
                          style: ElevatedButton.styleFrom(
                            backgroundColor: AppColors.danger,
                            foregroundColor: Colors.white,
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                            padding: const EdgeInsets.symmetric(vertical: 14),
                            elevation: 4,
                          ),
                          icon: const Icon(Icons.cancel_rounded, size: 18),
                          label: Text(
                            status == 'arrived' ? '✕ Cancel Ride' : '✕ Cancel Ride Request',
                            style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 15),
                          ),
                        ),

                      // Rate Driver Button on Completed
                      if (status == 'completed')
                        ElevatedButton.icon(
                          onPressed: () {
                            final rId = int.tryParse((currentRide['id'] ?? 0).toString()) ?? 0;
                            Navigator.push(
                              context,
                              MaterialPageRoute(
                                builder: (_) => MyRidesScreen(
                                  initialCategoryFilter: 'ride',
                                  initialTabIndex: 2,
                                  autoRateRideId: rId,
                                ),
                              ),
                            );
                          },
                          style: ElevatedButton.styleFrom(
                            backgroundColor: const Color(0xFFF59E0B),
                            foregroundColor: Colors.black,
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                            padding: const EdgeInsets.symmetric(vertical: 14),
                            elevation: 4,
                          ),
                          icon: const Icon(Icons.star_rounded, size: 20),
                          label: const Text(
                            '★ Rate Your Driver',
                            style: TextStyle(fontWeight: FontWeight.w900, fontSize: 15),
                          ),
                        ),
                    ],
                  ),
                ),
              ),
            ),
            ),
          ),
        ],
      ),
    );
  }

  bool _isUnpaidElectronic(Map<String, dynamic>? currentRide) {
    if (currentRide == null) return false;
    final method = (currentRide['payment_method'] ?? '').toString().toLowerCase();
    if (method == 'wallet' || method == 'rmc_account' || method == 'rmc_wallet' || method.contains('cash')) {
      return false;
    }
    final status = (currentRide['payment_status'] ?? '').toString().toLowerCase();
    final isElectronic = method.contains('authorizenet') || method.contains('anet') || method.contains('stripe') || method.contains('momo') || method.contains('card') || method.contains('mobile_money') || method.contains('pay');
    final isPaid = ['hold', 'authorized', 'authorized_hold', 'paid', 'completed'].contains(status);
    return isElectronic && !isPaid;
  }

  String _statusDescription(String status, String? driverName, [Map<String, dynamic>? currentRide]) {
    final d = driverName ?? 'Driver';
    final backupStatus = currentRide?['backup_status'];
    final assignmentType = currentRide?['driver_assignment_type'];

    if (status == 'pending') {
      if (backupStatus == 'searching') {
        return 'Searching for another chauffeur...';
      }
      if (backupStatus == 'waiting') {
        return 'Driver Found • Waiting for your confirmation';
      }
    }
    if (assignmentType == 'backup' && status == 'accepted') {
      return 'Driver Assigned • $d';
    }
    if (status == 'cancelled' && currentRide?['cancellation_reason'] != null && currentRide!['cancellation_reason'].toString().contains('No nearby')) {
      return 'No nearby chauffeur is currently available.';
    }

    switch (status) {
      case 'pending':
        if (_isUnpaidElectronic(currentRide)) {
          return 'Awaiting payment confirmation... Driver dispatch begins once payment is verified.';
        }
        return 'Contacting nearby verified drivers...';
      case 'accepted': return '$d has accepted your ride!';
      case 'en_route': return '$d is on the way to your pickup.';
      case 'arrived': return '$d has arrived! Please meet your driver.';
      case 'in_progress': return 'Trip in progress. Enjoy your journey!';
      case 'completed': return 'Trip completed! Safe travels.';
      default: return 'Ride active';
    }
  }

  void _checkAndShowBackupModal(Map<String, dynamic> ride) {
    final status = (ride['status'] ?? 'pending').toString();
    final backupStatus = ride['backup_status'];
    final backupDriver = ride['backup_driver'];

    if (status == 'pending' && backupStatus == 'waiting' && backupDriver != null) {
      final driverId = backupDriver['id'];
      if (_lastPromptedBackupDriverId != driverId) {
        _lastPromptedBackupDriverId = driverId;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) {
            _showBackupChauffeurDialog(ride, backupDriver);
          }
        });
      }
    }
  }

  void _showBackupChauffeurDialog(Map<String, dynamic> ride, Map<String, dynamic> backupDriver) {
    showDialog(
      context: context,
      barrierDismissible: false,
      builder: (ctx) => AlertDialog(
        backgroundColor: AppColors.surfaceDark,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(24),
          side: const BorderSide(color: AppColors.primary, width: 2),
        ),
        title: const Row(
          children: [
            Icon(Icons.shield_outlined, color: AppColors.primary, size: 24),
            SizedBox(width: 8),
            Expanded(
              child: Text(
                'Nearby Chauffeur Available',
                style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.bold),
              ),
            ),
          ],
        ),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text(
              'A nearby chauffeur is available to take your ride.\n\nWould you like to continue with this chauffeur?',
              style: TextStyle(color: AppColors.textLight, fontSize: 13.5, height: 1.3),
            ),
            const SizedBox(height: 16),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: AppColors.backgroundDark,
                borderRadius: BorderRadius.circular(16),
                border: Border.all(color: Colors.white10),
              ),
              child: Row(
                children: [
                  _buildAvatar(backupDriver['photo_url'], backupDriver['name'] ?? 'Chauffeur'),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          backupDriver['name'] ?? 'Backup Chauffeur',
                          style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 15),
                        ),
                        Text(
                          backupDriver['vehicle'] ?? 'Executive Sedan',
                          style: const TextStyle(color: AppColors.textMuted, fontSize: 12),
                        ),
                        Row(
                          children: [
                            const Icon(Icons.star_rounded, color: AppColors.primary, size: 14),
                            const SizedBox(width: 4),
                            Text(
                              '${backupDriver['rating'] ?? 4.9} · ${backupDriver['total_trips'] ?? 35} trips',
                              style: const TextStyle(color: AppColors.textMuted, fontSize: 11),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
        actionsPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        actions: [
          Row(
            children: [
              Expanded(
                child: OutlinedButton(
                  onPressed: _isRespondingToBackup
                      ? null
                      : () async {
                          Navigator.pop(ctx);
                          setState(() => _isRespondingToBackup = true);
                          final rideProv = Provider.of<RideProvider>(context, listen: false);
                          await rideProv.declineBackupDriver(ride['id']);
                          if (mounted) setState(() => _isRespondingToBackup = false);
                        },
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.danger,
                    side: const BorderSide(color: AppColors.danger),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    padding: const EdgeInsets.symmetric(vertical: 12),
                  ),
                  child: const Text('Decline', style: TextStyle(fontWeight: FontWeight.bold)),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: ElevatedButton(
                  onPressed: _isRespondingToBackup
                      ? null
                      : () async {
                          Navigator.pop(ctx);
                          setState(() => _isRespondingToBackup = true);
                          final rideProv = Provider.of<RideProvider>(context, listen: false);
                          await rideProv.confirmBackupDriver(ride['id']);
                          if (mounted) setState(() => _isRespondingToBackup = false);
                        },
                  style: ElevatedButton.styleFrom(
                    backgroundColor: AppColors.success,
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    padding: const EdgeInsets.symmetric(vertical: 12),
                  ),
                  child: const Text('Confirm', style: TextStyle(fontWeight: FontWeight.bold)),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _buildBackupConfirmationCard(Map<String, dynamic> ride, Map<String, dynamic> backupDriver) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.primary.withOpacity(0.08),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: AppColors.primary, width: 1.5),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Row(
            children: [
              Icon(Icons.shield_outlined, color: AppColors.primary, size: 20),
              SizedBox(width: 8),
              Expanded(
                child: Text(
                  'Nearby Chauffeur Available',
                  style: TextStyle(color: AppColors.primary, fontWeight: FontWeight.bold, fontSize: 14),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          const Text(
            'A nearby chauffeur is available to take your ride. Would you like to continue with this chauffeur?',
            style: TextStyle(color: AppColors.textLight, fontSize: 12.5, height: 1.3),
          ),
          const SizedBox(height: 12),
          Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: AppColors.backgroundDark,
              borderRadius: BorderRadius.circular(14),
            ),
            child: Row(
              children: [
                _buildAvatar(backupDriver['photo_url'], backupDriver['name'] ?? 'Chauffeur'),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        backupDriver['name'] ?? 'Backup Chauffeur',
                        style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 14),
                      ),
                      Text(
                        backupDriver['vehicle'] ?? 'Executive Sedan',
                        style: const TextStyle(color: AppColors.textMuted, fontSize: 11),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 12),
          Row(
            children: [
              Expanded(
                child: OutlinedButton(
                  onPressed: _isRespondingToBackup
                      ? null
                      : () async {
                          setState(() => _isRespondingToBackup = true);
                          final rideProv = Provider.of<RideProvider>(context, listen: false);
                          await rideProv.declineBackupDriver(ride['id']);
                          if (mounted) setState(() => _isRespondingToBackup = false);
                        },
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.danger,
                    side: const BorderSide(color: AppColors.danger),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                    padding: const EdgeInsets.symmetric(vertical: 10),
                  ),
                  child: const Text('Decline', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: ElevatedButton(
                  onPressed: _isRespondingToBackup
                      ? null
                      : () async {
                          setState(() => _isRespondingToBackup = true);
                          final rideProv = Provider.of<RideProvider>(context, listen: false);
                          await rideProv.confirmBackupDriver(ride['id']);
                          if (mounted) setState(() => _isRespondingToBackup = false);
                        },
                  style: ElevatedButton.styleFrom(
                    backgroundColor: AppColors.success,
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                    padding: const EdgeInsets.symmetric(vertical: 10),
                  ),
                  child: const Text('Confirm', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _buildLiveTrackingEtaHeroCard({
    required Map<String, dynamic> currentRide,
    required String status,
    required dynamic etaMinutes,
    required dynamic etaArrivalTime,
    required dynamic etaDistanceText,
    required dynamic badgeTitle,
    required dynamic badgeSubtitle,
    String? driverName,
  }) {
    final isDropoff = status == 'in_progress';
    final isArrived = status == 'arrived';
    final accentColor = isDropoff
        ? const Color(0xFFF59E0B)
        : (isArrived ? const Color(0xFF3B82F6) : const Color(0xFF10B981));

    final stageTitle = badgeTitle?.toString() ??
        (isDropoff
            ? 'EN ROUTE TO DESTINATION'
            : (isArrived ? 'DRIVER ARRIVED AT PICKUP' : 'DRIVER MOVING TO PICKUP'));

    final stageSubtitle = badgeSubtitle?.toString() ??
        (isDropoff
            ? (etaDistanceText != null ? '$etaDistanceText remaining to destination' : 'Heading directly to dropoff point')
            : (isArrived
                ? 'Your driver is waiting outside'
                : (etaDistanceText != null ? '$etaDistanceText away from your location' : 'Driver on the way')));

    final etaMainDisplay = isArrived
        ? 'Driver Arrived'
        : (etaMinutes != null ? '~$etaMinutes min' : (isDropoff ? 'Trip Ongoing' : 'Approaching'));

    final etaArrivalClock = etaArrivalTime != null && etaArrivalTime.toString().isNotEmpty
        ? (isDropoff ? 'Est. Dropoff: $etaArrivalTime' : 'Est. Pickup: $etaArrivalTime')
        : (isArrived ? 'Waiting for passenger' : 'GPS Tracking Active');

    return Container(
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        color: const Color(0xFF0F172A),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: accentColor.withOpacity(0.45), width: 1.5),
        boxShadow: [
          BoxShadow(
            color: accentColor.withOpacity(0.12),
            blurRadius: 18,
            offset: const Offset(0, 4),
          ),
        ],
      ),
      child: Column(
        children: [
          // Top Status Ribbon
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
            decoration: BoxDecoration(
              color: accentColor.withOpacity(0.14),
              borderRadius: const BorderRadius.vertical(top: Radius.circular(18)),
            ),
            child: Row(
              children: [
                Container(
                  width: 8,
                  height: 8,
                  decoration: BoxDecoration(
                    color: accentColor,
                    shape: BoxShape.circle,
                    boxShadow: [
                      BoxShadow(
                        color: accentColor.withOpacity(0.8),
                        blurRadius: 6,
                        spreadRadius: 1,
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    stageTitle,
                    style: TextStyle(
                      color: accentColor,
                      fontSize: 10.5,
                      fontWeight: FontWeight.w900,
                      letterSpacing: 0.8,
                    ),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                  decoration: BoxDecoration(
                    color: Colors.black.withOpacity(0.4),
                    borderRadius: BorderRadius.circular(10),
                    border: Border.all(color: accentColor.withOpacity(0.3)),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(Icons.gps_fixed_rounded, color: accentColor, size: 11),
                      const SizedBox(width: 4),
                      Text(
                        isDropoff ? 'TRIP GPS' : 'PICKUP GPS',
                        style: TextStyle(
                          color: accentColor,
                          fontSize: 9,
                          fontWeight: FontWeight.w800,
                          letterSpacing: 0.5,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),

          // Main ETA Body
          Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  crossAxisAlignment: CrossAxisAlignment.center,
                  children: [
                    Container(
                      width: 50,
                      height: 50,
                      decoration: BoxDecoration(
                        color: accentColor.withOpacity(0.12),
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: accentColor.withOpacity(0.25)),
                      ),
                      alignment: Alignment.center,
                      child: Icon(
                        isDropoff
                            ? Icons.navigation_rounded
                            : (isArrived ? Icons.pin_drop_rounded : Icons.directions_car_filled_rounded),
                        color: accentColor,
                        size: 26,
                      ),
                    ),
                    const SizedBox(width: 14),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            crossAxisAlignment: CrossAxisAlignment.baseline,
                            textBaseline: TextBaseline.alphabetic,
                            children: [
                              Text(
                                etaMainDisplay,
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 22,
                                  fontWeight: FontWeight.w900,
                                  letterSpacing: -0.5,
                                ),
                              ),
                              if (etaMinutes != null && !isArrived) ...[
                                const SizedBox(width: 6),
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                                  decoration: BoxDecoration(
                                    color: accentColor.withOpacity(0.18),
                                    borderRadius: BorderRadius.circular(6),
                                  ),
                                  child: Text(
                                    'LIVE',
                                    style: TextStyle(
                                      color: accentColor,
                                      fontSize: 9,
                                      fontWeight: FontWeight.w900,
                                      letterSpacing: 0.5,
                                    ),
                                  ),
                                ),
                              ],
                            ],
                          ),
                          const SizedBox(height: 3),
                          Text(
                            stageSubtitle,
                            style: TextStyle(
                              color: Colors.white.withOpacity(0.75),
                              fontSize: 12,
                              fontWeight: FontWeight.w500,
                            ),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ],
                      ),
                    ),
                  ],
                ),

                const SizedBox(height: 12),
                const Divider(color: Colors.white10, height: 1),
                const SizedBox(height: 10),

                // Arrival Clock Time & Distance details row
                Row(
                  children: [
                    Expanded(
                      child: Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
                        decoration: BoxDecoration(
                          color: Colors.black26,
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: Colors.white10),
                        ),
                        child: Row(
                          children: [
                            Icon(Icons.schedule_rounded, color: accentColor, size: 16),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                etaArrivalClock,
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 11.5,
                                  fontWeight: FontWeight.w700,
                                ),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    if (etaDistanceText != null && etaDistanceText.toString().isNotEmpty) ...[
                      const SizedBox(width: 8),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
                        decoration: BoxDecoration(
                          color: Colors.black26,
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: Colors.white10),
                        ),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            const Icon(Icons.route_rounded, color: Colors.white70, size: 16),
                            const SizedBox(width: 6),
                            Text(
                              etaDistanceText.toString(),
                              style: const TextStyle(
                                color: Colors.white,
                                fontSize: 11.5,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildSecurePinCard(Map<String, dynamic> currentRide, String status) {
    final rawPin = currentRide['start_pin'] ?? currentRide['otp'] ?? currentRide['pin'] ?? widget.ride['start_pin'] ?? widget.ride['otp'];
    final pin = rawPin?.toString() ?? '4821';
    final isVerified = ['in_progress', 'completed'].contains(status.toLowerCase());

    return Container(
      margin: const EdgeInsets.only(bottom: 16),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFF131D33),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(
          color: isVerified ? const Color(0xFF10B981).withOpacity(0.4) : const Color(0xFFF59E0B).withOpacity(0.4),
          width: 1.5,
        ),
        boxShadow: [
          BoxShadow(
            color: (isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B)).withOpacity(0.08),
            blurRadius: 16,
            offset: const Offset(0, 4),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: (isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B)).withOpacity(0.18),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Icon(
                  isVerified ? Icons.verified_user_rounded : Icons.shield_rounded,
                  color: isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B),
                  size: 20,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'SECURE RIDE VERIFICATION',
                      style: TextStyle(
                        color: isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B),
                        fontSize: 9.5,
                        fontWeight: FontWeight.w900,
                        letterSpacing: 0.8,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      isVerified ? 'PIN Verified • Trip in Progress' : '4-Digit Start Ride PIN',
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 14,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ],
                ),
              ),
              InkWell(
                onTap: () {
                  Clipboard.setData(ClipboardData(text: pin));
                  ScaffoldMessenger.of(context).showSnackBar(
                    const SnackBar(
                      content: Text('✓ 4-Digit Ride PIN copied to clipboard!'),
                      duration: Duration(seconds: 2),
                      backgroundColor: Color(0xFF10B981),
                    ),
                  );
                },
                borderRadius: BorderRadius.circular(12),
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                  decoration: BoxDecoration(
                    color: Colors.black,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(
                      color: isVerified ? const Color(0xFF10B981).withOpacity(0.6) : const Color(0xFFF59E0B).withOpacity(0.6),
                      width: 1.5,
                    ),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        pin,
                        style: TextStyle(
                          color: isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B),
                          fontFamily: 'monospace',
                          fontSize: 18,
                          fontWeight: FontWeight.w900,
                          letterSpacing: 3,
                        ),
                      ),
                      const SizedBox(width: 6),
                      Icon(
                        Icons.copy_rounded,
                        size: 13,
                        color: isVerified ? const Color(0xFF10B981) : const Color(0xFFF59E0B),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text(
            isVerified
                ? 'Your 4-digit PIN was verified with your driver. Sit back, relax, and enjoy your journey!'
                : 'Share this 4-digit PIN with your driver upon arrival. The driver must verify this PIN before starting the ride.',
            style: const TextStyle(color: Colors.white70, fontSize: 11.5, height: 1.35),
          ),
        ],
      ),
    );
  }
}
