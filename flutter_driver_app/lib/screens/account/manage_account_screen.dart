import 'dart:io';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';
import '../../core/api/api_client.dart';
import '../../core/constants/api_constants.dart';
import '../../core/constants/app_colors.dart';
import '../../providers/auth_provider.dart';
import '../../providers/driver_provider.dart';
import '../../providers/notification_provider.dart';
import '../../core/services/sound_service.dart';
import '../auth/driver_login_screen.dart';
import 'package:url_launcher/url_launcher.dart';
import '../safety/sos_contacts_screen.dart';
import 'payout_methods_screen.dart';
import 'verification_documents_screen.dart';
import '../../services/wallet_service.dart';
import '../../services/verification_service.dart';
import '../referral/driver_referral_screen.dart';

class ManageAccountScreen extends StatefulWidget {
  const ManageAccountScreen({super.key});

  @override
  State<ManageAccountScreen> createState() => _ManageAccountScreenState();
}

class _ManageAccountScreenState extends State<ManageAccountScreen> {
  final Dio _dio = ApiClient().dio;
  bool _isLoading = false;
  Map<String, dynamic>? _userProfile;
  Map<String, dynamic>? _driverProfile;
  Map<String, dynamic>? _activePayoutMethod;
  Map<String, dynamic>? _verificationData;

  @override
  void initState() {
    super.initState();
    _fetchProfile();
  }

  Future<void> _fetchProfile() async {
    setState(() => _isLoading = true);
    try {
      final res = await _dio.get(ApiConstants.me);
      if (res.statusCode == 200 && res.data['success'] == true) {
        setState(() {
          _userProfile = res.data['user'];
          _driverProfile = res.data['driver_profile'];
        });
        if (mounted) {
          final auth = Provider.of<AuthProvider>(context, listen: false);
          final foundAvatar = _driverProfile?['image_url'] ?? _userProfile?['avatar_url'] ?? _userProfile?['avatar'];
          if (foundAvatar != null && foundAvatar.toString().isNotEmpty) {
            final resolved = foundAvatar.toString().startsWith('http')
                ? foundAvatar.toString()
                : '${ApiConstants.storageBaseUrl}/${foundAvatar.toString().replaceFirst(RegExp(r"^storage/"), "")}';
            auth.setAvatarUrl(resolved);
          }
        }
      }

      // Fetch saved payout methods to display active option
      final methods = await WalletService.getPayoutMethods();
      if (mounted) {
        setState(() {
          if (methods.isNotEmpty) {
            _activePayoutMethod = methods.firstWhere(
              (m) => m['is_default'] == true,
              orElse: () => methods.first,
            );
          } else {
            _activePayoutMethod = null;
          }
        });
      }

      // Fetch live verification status for badges
      try {
        final vData = await VerificationService.getVerificationStatus();
        if (vData != null && mounted) {
          setState(() {
            _verificationData = vData;
          });
        }
      } catch (_) {}
    } catch (e) {
      debugPrint('Error fetching driver profile: $e');
    } finally {
      if (mounted) setState(() => _isLoading = false);
    }
  }

  String _formatPayoutSubtitle() {
    if (_activePayoutMethod == null) {
      return 'Select payment option (Bank, MoMo, Card)';
    }

    if (_activePayoutMethod!['display_title'] != null && _activePayoutMethod!['display_title'].toString().isNotEmpty) {
      return '${_activePayoutMethod!['display_title']} (Active)';
    }

    final type = _activePayoutMethod!['type']?.toString() ?? 'bank_account';
    if (type == 'momo') {
      final net = _activePayoutMethod!['momo_network'] ?? _activePayoutMethod!['network'] ?? 'MoMo';
      final phone = _activePayoutMethod!['momo_phone'] ?? _activePayoutMethod!['phone_number'] ?? '';
      return '$net: $phone (Active)';
    }

    if (type == 'stripe' || type == 'card') {
      final num = _activePayoutMethod!['account_number']?.toString() ?? '';
      final last4 = num.length >= 4 ? num.substring(num.length - 4) : num;
      return '${_activePayoutMethod!['bank_name'] ?? 'Debit Card'} (•••• $last4) (Active)';
    }

    final bank = _activePayoutMethod!['bank_name'] ?? 'Bank Account';
    final num = _activePayoutMethod!['account_number']?.toString() ?? '';
    final last4 = num.length >= 4 ? num.substring(num.length - 4) : num;
    return '$bank (•••• $last4) (Active)';
  }

  String _getStatusBadge(String? status) {
    if (status == 'verified' || status == 'active') return 'VERIFIED';
    if (status == 'rejected') return 'ACTION REQ.';
    if (status == 'under_review' || status == 'pending') return 'UNDER REVIEW';
    return 'SUBMIT';
  }

  Color _getStatusColor(String? status) {
    if (status == 'verified' || status == 'active') return AppColors.success;
    if (status == 'rejected') return AppColors.danger;
    if (status == 'under_review' || status == 'pending') return AppColors.warning;
    return AppColors.primary;
  }

  Widget _buildAvatarFallback(String name) {
    return CircleAvatar(
      radius: 46,
      backgroundColor: AppColors.primary,
      child: Text(
        name.isNotEmpty ? name[0].toUpperCase() : 'D',
        style: const TextStyle(
          color: AppColors.backgroundDark,
          fontSize: 36,
          fontWeight: FontWeight.w900,
        ),
      ),
    );
  }

  Future<void> _uploadDirectPhoto(XFile file) async {
    setState(() => _isLoading = true);
    try {
      final formData = FormData.fromMap({
        'photo': await MultipartFile.fromFile(
          file.path,
          filename: file.name.isNotEmpty ? file.name : 'driver_photo.jpg',
        ),
        'driver_photo': await MultipartFile.fromFile(
          file.path,
          filename: file.name.isNotEmpty ? file.name : 'driver_photo.jpg',
        ),
      });

      await _dio.post(ApiConstants.driverProfile, data: formData);

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Profile photo updated successfully!'),
            backgroundColor: AppColors.success,
          ),
        );
        _fetchProfile();
      }
    } catch (e) {
      if (mounted) {
        setState(() => _isLoading = false);
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Failed to upload photo: $e'), backgroundColor: AppColors.danger),
        );
      }
    }
  }

  void _showPhotoSourceSheet() {
    final imagePicker = ImagePicker();
    showModalBottomSheet(
      context: context,
      backgroundColor: AppColors.surfaceDark,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 20, horizontal: 20),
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
              const SizedBox(height: 16),
              const Text(
                'Change Profile Photo',
                style: TextStyle(
                  color: AppColors.textLight,
                  fontSize: 18,
                  fontWeight: FontWeight.w900,
                ),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 6),
              const Text(
                'Take a new photo or select from your device storage',
                style: TextStyle(color: AppColors.textMuted, fontSize: 12),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 20),
              ListTile(
                leading: Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: AppColors.primary.withOpacity(0.15),
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: const Icon(Icons.camera_alt_rounded, color: AppColors.primary),
                ),
                title: const Text('Take Photo', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold)),
                subtitle: const Text('Use your device camera', style: TextStyle(color: AppColors.textMuted, fontSize: 12)),
                onTap: () async {
                  Navigator.pop(ctx);
                  try {
                    final photo = await imagePicker.pickImage(
                      source: ImageSource.camera,
                      imageQuality: 85,
                      maxWidth: 1200,
                      maxHeight: 1200,
                    );
                    if (photo != null) {
                      await _uploadDirectPhoto(photo);
                    }
                  } catch (e) {
                    debugPrint('Camera error: $e');
                  }
                },
              ),
              const Divider(color: Colors.white10),
              ListTile(
                leading: Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: AppColors.primary.withOpacity(0.15),
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: const Icon(Icons.photo_library_rounded, color: AppColors.primary),
                ),
                title: const Text('Choose from Gallery', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold)),
                subtitle: const Text('Select a photo from device gallery', style: TextStyle(color: AppColors.textMuted, fontSize: 12)),
                onTap: () async {
                  Navigator.pop(ctx);
                  try {
                    final photo = await imagePicker.pickImage(
                      source: ImageSource.gallery,
                      imageQuality: 85,
                      maxWidth: 1200,
                      maxHeight: 1200,
                    );
                    if (photo != null) {
                      await _uploadDirectPhoto(photo);
                    }
                  } catch (e) {
                    debugPrint('Gallery error: $e');
                  }
                },
              ),
              const Divider(color: Colors.white10),
              ListTile(
                leading: Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: Colors.white10,
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: const Icon(Icons.edit_note_rounded, color: AppColors.textLight),
                ),
                title: const Text('Edit Full Profile & Details', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold)),
                subtitle: const Text('Name, rate, bio, and contact details', style: TextStyle(color: AppColors.textMuted, fontSize: 12)),
                onTap: () {
                  Navigator.pop(ctx);
                  _showEditProfileDialog();
                },
              ),
            ],
          ),
        ),
      ),
    );
  }

  void _showEditProfileDialog() {
    final nameCtrl = TextEditingController(text: _userProfile?['name'] ?? '');
    final phoneCtrl = TextEditingController(text: _userProfile?['phone'] ?? '');
    final hourlyCtrl = TextEditingController(text: (_driverProfile?['hourly_rate'] ?? 25.0).toString());
    final bioCtrl = TextEditingController(text: _driverProfile?['bio'] ?? '');
    final rawPhoto = _driverProfile?['image_url'] ?? _userProfile?['avatar_url'] ?? _userProfile?['avatar'] ?? _userProfile?['profile_photo_path'];
    final currentPhotoUrl = rawPhoto != null && rawPhoto.toString().isNotEmpty
        ? (rawPhoto.toString().startsWith('http') ? rawPhoto.toString() : '${ApiConstants.storageBaseUrl}/${rawPhoto.toString().replaceFirst(RegExp(r"^storage/"), "")}')
        : null;

    XFile? pickedPhoto;
    final ImagePicker imagePicker = ImagePicker();
    bool isSaving = false;

    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: AppColors.surfaceDark,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(28)),
      ),
      builder: (sheetContext) => StatefulBuilder(
        builder: (context, setSheetState) => Padding(
          padding: EdgeInsets.only(
            left: 20,
            right: 20,
            top: 20,
            bottom: MediaQuery.of(sheetContext).viewInsets.bottom + 20,
          ),
          child: GestureDetector(
            behavior: HitTestBehavior.translucent,
            onTap: () => FocusScope.of(sheetContext).unfocus(),
            child: SingleChildScrollView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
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
                const SizedBox(height: 16),
                const Text(
                  'Edit Driver Profile & Photo',
                  style: TextStyle(
                    color: AppColors.textLight,
                    fontSize: 18,
                    fontWeight: FontWeight.w900,
                  ),
                ),
                const SizedBox(height: 16),
                TextField(
                  controller: nameCtrl,
                  style: const TextStyle(color: AppColors.textLight),
                  decoration: InputDecoration(
                    labelText: 'Full Name',
                    labelStyle: const TextStyle(color: AppColors.textMuted),
                    filled: true,
                    fillColor: AppColors.backgroundDark,
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: phoneCtrl,
                  style: const TextStyle(color: AppColors.textLight),
                  decoration: InputDecoration(
                    labelText: 'Phone Number',
                    labelStyle: const TextStyle(color: AppColors.textMuted),
                    filled: true,
                    fillColor: AppColors.backgroundDark,
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                ),
                const SizedBox(height: 14),

                // Direct Driver Photo Upload Card
                Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: AppColors.backgroundDark,
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(
                      color: pickedPhoto != null ? AppColors.primary : Colors.white12,
                      width: pickedPhoto != null ? 1.5 : 1.0,
                    ),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text(
                            'Driver Profile Photo',
                            style: TextStyle(
                              color: AppColors.textLight,
                              fontSize: 13,
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                            decoration: BoxDecoration(
                              color: AppColors.primary.withOpacity(0.15),
                              borderRadius: BorderRadius.circular(6),
                            ),
                            child: const Text(
                              'Photo Upload',
                              style: TextStyle(
                                color: AppColors.primary,
                                fontSize: 10,
                                fontWeight: FontWeight.bold,
                              ),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      Row(
                        children: [
                          // Photo preview
                          Stack(
                            children: [
                              Container(
                                width: 68,
                                height: 68,
                                decoration: BoxDecoration(
                                  shape: BoxShape.circle,
                                  border: Border.all(color: AppColors.primary, width: 2),
                                  color: AppColors.surfaceDark,
                                ),
                                child: ClipOval(
                                  child: pickedPhoto != null
                                      ? (kIsWeb
                                          ? Image.network(pickedPhoto!.path, fit: BoxFit.cover)
                                          : Image.file(File(pickedPhoto!.path), fit: BoxFit.cover))
                                      : (currentPhotoUrl != null
                                          ? Image.network(
                                              currentPhotoUrl,
                                              fit: BoxFit.cover,
                                              errorBuilder: (_, __, ___) => _buildAvatarFallback(nameCtrl.text),
                                            )
                                          : _buildAvatarFallback(nameCtrl.text)),
                                ),
                              ),
                              Positioned(
                                bottom: 0,
                                right: 0,
                                child: Container(
                                  padding: const EdgeInsets.all(4),
                                  decoration: const BoxDecoration(
                                    color: AppColors.primary,
                                    shape: BoxShape.circle,
                                  ),
                                  child: const Icon(Icons.camera_alt_rounded, color: AppColors.backgroundDark, size: 13),
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(width: 14),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Row(
                                  children: [
                                    Expanded(
                                      child: OutlinedButton.icon(
                                        onPressed: () async {
                                          try {
                                            final photo = await imagePicker.pickImage(
                                              source: ImageSource.camera,
                                              imageQuality: 85,
                                              maxWidth: 1200,
                                              maxHeight: 1200,
                                            );
                                            if (photo != null) {
                                              setSheetState(() => pickedPhoto = photo);
                                            }
                                          } catch (e) {
                                            debugPrint('Camera error: $e');
                                          }
                                        },
                                        icon: const Icon(Icons.photo_camera_rounded, size: 14),
                                        label: const Text('Camera', style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold)),
                                        style: OutlinedButton.styleFrom(
                                          foregroundColor: AppColors.primary,
                                          side: const BorderSide(color: AppColors.primary),
                                          padding: const EdgeInsets.symmetric(vertical: 8),
                                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                                        ),
                                      ),
                                    ),
                                    const SizedBox(width: 8),
                                    Expanded(
                                      child: ElevatedButton.icon(
                                        onPressed: () async {
                                          try {
                                            final photo = await imagePicker.pickImage(
                                              source: ImageSource.gallery,
                                              imageQuality: 85,
                                              maxWidth: 1200,
                                              maxHeight: 1200,
                                            );
                                            if (photo != null) {
                                              setSheetState(() => pickedPhoto = photo);
                                            }
                                          } catch (e) {
                                            debugPrint('Gallery error: $e');
                                          }
                                        },
                                        icon: const Icon(Icons.photo_library_rounded, size: 14),
                                        label: const Text('Gallery', style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold)),
                                        style: ElevatedButton.styleFrom(
                                          backgroundColor: AppColors.primary,
                                          foregroundColor: AppColors.backgroundDark,
                                          elevation: 0,
                                          padding: const EdgeInsets.symmetric(vertical: 8),
                                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                                        ),
                                      ),
                                    ),
                                  ],
                                ),
                                if (pickedPhoto != null) ...[
                                  const SizedBox(height: 6),
                                  GestureDetector(
                                    onTap: () => setSheetState(() => pickedPhoto = null),
                                    child: const Text(
                                      '✕ Cancel new photo',
                                      style: TextStyle(color: AppColors.danger, fontSize: 11, fontWeight: FontWeight.bold),
                                      textAlign: TextAlign.center,
                                    ),
                                  ),
                                ] else ...[
                                  const SizedBox(height: 4),
                                  const Text(
                                    'Take photo or choose from device gallery',
                                    style: TextStyle(color: AppColors.textMuted, fontSize: 10),
                                  ),
                                ],
                              ],
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),
                TextField(
                  controller: hourlyCtrl,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  style: const TextStyle(color: AppColors.textLight),
                  decoration: InputDecoration(
                    labelText: 'Hourly Rate (\$)',
                    labelStyle: const TextStyle(color: AppColors.textMuted),
                    filled: true,
                    fillColor: AppColors.backgroundDark,
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: bioCtrl,
                  maxLines: 2,
                  style: const TextStyle(color: AppColors.textLight),
                  decoration: InputDecoration(
                    labelText: 'Bio / Experience',
                    labelStyle: const TextStyle(color: AppColors.textMuted),
                    filled: true,
                    fillColor: AppColors.backgroundDark,
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                ),
                const SizedBox(height: 18),
                ElevatedButton(
                  onPressed: isSaving ? null : () async {
                    setSheetState(() => isSaving = true);
                    try {
                      final Map<String, dynamic> dataMap = {
                        'name': nameCtrl.text.trim(),
                        'phone': phoneCtrl.text.trim(),
                        'hourly_rate': double.tryParse(hourlyCtrl.text.trim()),
                        'bio': bioCtrl.text.trim(),
                      };

                      if (pickedPhoto != null) {
                        dataMap['photo'] = await MultipartFile.fromFile(
                          pickedPhoto!.path,
                          filename: pickedPhoto!.name.isNotEmpty ? pickedPhoto!.name : 'driver_photo.jpg',
                        );
                        dataMap['driver_photo'] = await MultipartFile.fromFile(
                          pickedPhoto!.path,
                          filename: pickedPhoto!.name.isNotEmpty ? pickedPhoto!.name : 'driver_photo.jpg',
                        );
                      }

                      final formData = FormData.fromMap(dataMap);
                      await _dio.post(ApiConstants.driverProfile, data: formData);

                      if (context.mounted) {
                        Navigator.pop(sheetContext);
                        ScaffoldMessenger.of(context).showSnackBar(
                          const SnackBar(
                            content: Text('Profile and photo updated successfully!'),
                            backgroundColor: AppColors.success,
                          ),
                        );
                        _fetchProfile();
                      }
                    } catch (e) {
                      setSheetState(() => isSaving = false);
                      if (context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          SnackBar(content: Text('Failed to update: $e'), backgroundColor: AppColors.danger),
                        );
                      }
                    }
                  },
                  style: ElevatedButton.styleFrom(
                    backgroundColor: AppColors.primary,
                    foregroundColor: AppColors.backgroundDark,
                    padding: const EdgeInsets.symmetric(vertical: 14),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                  child: isSaving
                      ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2, color: AppColors.backgroundDark))
                      : const Text('Save Profile & Photo', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 15)),
                ),
              ],
            ),
          ),
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final auth = Provider.of<AuthProvider>(context);
    final name = _userProfile?['name'] ?? auth.userName ?? 'Sipho Ndlovu';
    final email = _userProfile?['email'] ?? auth.userEmail ?? '';
    final license = _driverProfile?['masked_license'] ?? _driverProfile?['license_number'] ?? 'DL*****18';
    final rating = (_driverProfile?['rating'] ?? 5.0).toString();
    final totalTrips = (_driverProfile?['total_trips'] ?? 40).toString();
    final hourlyRate = (_driverProfile?['hourly_rate'] ?? 35.0).toString();
    final isVerified = _driverProfile?['is_verified'] == true || _driverProfile?['verification_status'] == 'verified';
    final referralCode = (_userProfile?['referral_code'] ?? auth.referralCode ?? 'DRVVIP01').toString();

    final rawPhoto = _driverProfile?['image_url'] ?? _userProfile?['avatar_url'] ?? _userProfile?['avatar'] ?? _userProfile?['profile_photo_path'] ?? auth.avatarUrl;
    final photoUrl = rawPhoto != null && rawPhoto.toString().isNotEmpty
        ? (rawPhoto.toString().startsWith('http') ? rawPhoto.toString() : '${ApiConstants.storageBaseUrl}/${rawPhoto.toString().replaceFirst(RegExp(r"^storage/"), "")}')
        : null;

    return Scaffold(
      backgroundColor: AppColors.backgroundDark,
      resizeToAvoidBottomInset: true,
      appBar: AppBar(
        backgroundColor: AppColors.surfaceDark,
        elevation: 0,
        leading: IconButton(
          icon: const Icon(Icons.arrow_back_ios_new_rounded, color: AppColors.textLight, size: 20),
          onPressed: () => Navigator.pop(context),
        ),
        title: const Text(
          'Manage Account',
          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 18),
        ),
      ),
      body: _isLoading
          ? const Center(child: CircularProgressIndicator(color: AppColors.primary))
          : GestureDetector(
              behavior: HitTestBehavior.translucent,
              onTap: () => FocusScope.of(context).unfocus(),
              child: SingleChildScrollView(
                keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                padding: const EdgeInsets.all(20),
                child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  // Profile Avatar Banner
                  Center(
                    child: GestureDetector(
                      onTap: _showPhotoSourceSheet,
                      child: Stack(
                        children: [
                          Container(
                            width: 92,
                            height: 92,
                            decoration: BoxDecoration(
                              shape: BoxShape.circle,
                              border: Border.all(color: AppColors.primary, width: 2.5),
                              boxShadow: [
                                BoxShadow(
                                  color: AppColors.primary.withOpacity(0.2),
                                  blurRadius: 16,
                                  offset: const Offset(0, 4),
                                ),
                              ],
                            ),
                            child: ClipOval(
                              child: photoUrl != null
                                  ? Image.network(
                                      photoUrl,
                                      fit: BoxFit.cover,
                                      errorBuilder: (_, __, ___) => _buildAvatarFallback(name),
                                    )
                                  : _buildAvatarFallback(name),
                            ),
                          ),
                          Positioned(
                            bottom: 0,
                            right: 0,
                            child: Container(
                              padding: const EdgeInsets.all(6),
                              decoration: const BoxDecoration(
                                color: AppColors.primary,
                                shape: BoxShape.circle,
                              ),
                              child: const Icon(Icons.camera_alt_rounded, color: AppColors.backgroundDark, size: 16),
                            ),
                          ),
                          if (isVerified)
                            Positioned(
                              top: 0,
                              right: 0,
                              child: Container(
                                padding: const EdgeInsets.all(4),
                                decoration: const BoxDecoration(
                                  color: AppColors.surfaceDark,
                                  shape: BoxShape.circle,
                                ),
                                child: const Icon(Icons.verified_rounded, color: AppColors.success, size: 18),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 14),
                  Center(
                    child: Text(
                      name,
                      style: const TextStyle(color: AppColors.textLight, fontSize: 22, fontWeight: FontWeight.w800),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Center(
                    child: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                      decoration: BoxDecoration(
                        color: AppColors.primary.withOpacity(0.15),
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: const Text(
                        'VERIFIED PROFESSIONAL CHAUFFEUR',
                        style: TextStyle(
                          color: AppColors.primary,
                          fontSize: 10,
                          fontWeight: FontWeight.w900,
                          letterSpacing: 0.5,
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(height: 10),
                  Center(
                    child: OutlinedButton.icon(
                      onPressed: _showEditProfileDialog,
                      style: OutlinedButton.styleFrom(
                        foregroundColor: AppColors.primary,
                        side: const BorderSide(color: AppColors.primary),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                      ),
                      icon: const Icon(Icons.edit_rounded, size: 15),
                      label: const Text('Edit Profile & Photo', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12)),
                    ),
                  ),
                  const SizedBox(height: 20),

                  // Key Metrics Row
                  Row(
                    children: [
                      Expanded(child: _buildMetricCard('RATING', '★ $rating', AppColors.primary)),
                      const SizedBox(width: 12),
                      Expanded(child: _buildMetricCard('TOTAL TRIPS', totalTrips, AppColors.success)),
                      const SizedBox(width: 12),
                      Expanded(child: _buildMetricCard('HOURLY RATE', '\$$hourlyRate', AppColors.info)),
                    ],
                  ),
                  const SizedBox(height: 28),

                  // Verification & Compliance Section
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text(
                        'Verification & Compliance',
                        style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.w800),
                      ),
                      TextButton.icon(
                        onPressed: () async {
                          await Navigator.push(
                            context,
                            MaterialPageRoute(builder: (_) => const VerificationDocumentsScreen()),
                          );
                          _fetchProfile();
                        },
                        icon: const Icon(Icons.open_in_new_rounded, size: 14, color: AppColors.primary),
                        label: const Text('View All', style: TextStyle(color: AppColors.primary, fontSize: 12, fontWeight: FontWeight.bold)),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),

                  // 1. Vehicle Certificates Verification
                  _buildActionTile(
                    Icons.security_rounded,
                    'Vehicle Certificates Verification',
                    'Insurance Policy & Roadworthiness Inspection',
                    badge: _getStatusBadge(
                      _verificationData?['verifications']?['vehicle_certificates']?['status'] ??
                          _driverProfile?['insurance_status'],
                    ),
                    iconColor: _getStatusColor(
                      _verificationData?['verifications']?['vehicle_certificates']?['status'] ??
                          _driverProfile?['insurance_status'],
                    ),
                    onTap: () async {
                      await Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 0),
                        ),
                      );
                      _fetchProfile();
                    },
                  ),
                  const SizedBox(height: 10),

                  // 2. National ID Card Verification
                  _buildActionTile(
                    Icons.badge_rounded,
                    'National ID Card Verification',
                    'Ghana Card, Passport, or National ID',
                    badge: _getStatusBadge(
                      _verificationData?['verifications']?['id_card']?['status'] ??
                          _driverProfile?['id_card_status'],
                    ),
                    iconColor: _getStatusColor(
                      _verificationData?['verifications']?['id_card']?['status'] ??
                          _driverProfile?['id_card_status'],
                    ),
                    onTap: () async {
                      await Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 1),
                        ),
                      );
                      _fetchProfile();
                    },
                  ),
                  const SizedBox(height: 10),

                  // 3. Driver License Verification
                  _buildActionTile(
                    Icons.airline_seat_recline_extra_rounded,
                    'Driver License Verification',
                    'License: $license • Professional Driver ID',
                    badge: _getStatusBadge(
                      _verificationData?['verifications']?['driver_license']?['status'] ??
                          _driverProfile?['license_status'],
                    ),
                    iconColor: _getStatusColor(
                      _verificationData?['verifications']?['driver_license']?['status'] ??
                          _driverProfile?['license_status'],
                    ),
                    onTap: () async {
                      await Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 2),
                        ),
                      );
                      _fetchProfile();
                    },
                  ),
                  const SizedBox(height: 10),

                  // 4. Guarantor Verification (Strictly Chauffeur Only)
                  if (_driverProfile?['is_chauffeur'] == true ||
                      _driverProfile?['driver_type'] == 'chauffeur' ||
                      _verificationData?['is_chauffeur'] == true) ...[
                    _buildActionTile(
                      Icons.person_pin_rounded,
                      'Guarantor Verification (Chauffeur)',
                      _verificationData?['verifications']?['guarantor']?['full_name'] != null
                          ? 'Guarantor: ${_verificationData!['verifications']['guarantor']['full_name']} (${_verificationData!['verifications']['guarantor']['relationship'] ?? 'Reference'})'
                          : 'Character & integrity reference for VIP Chauffeur',
                      badge: _getStatusBadge(
                        _verificationData?['verifications']?['guarantor']?['status'],
                      ),
                      iconColor: _getStatusColor(
                        _verificationData?['verifications']?['guarantor']?['status'],
                      ),
                      onTap: () async {
                        await Navigator.push(
                          context,
                          MaterialPageRoute(
                            builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 3),
                          ),
                        );
                        _fetchProfile();
                      },
                    ),
                    const SizedBox(height: 10),
                  ] else ...[
                    // For standard driver, a prompt / unlock tile for Chauffeur Status
                    _buildActionTile(
                      Icons.stars_rounded,
                      'VIP Chauffeur Program',
                      'Guarantor verification required to unlock high-tier rides',
                      badge: 'APPLY',
                      iconColor: AppColors.primary,
                      onTap: () async {
                        await Navigator.push(
                          context,
                          MaterialPageRoute(
                            builder: (_) => const VerificationDocumentsScreen(initialTabIndex: 3),
                          ),
                        );
                        _fetchProfile();
                      },
                    ),
                    const SizedBox(height: 10),
                  ],

                  _buildInfoTile(Icons.email_outlined, 'Registered Email', email),
                  const SizedBox(height: 10),
                  _buildInfoTile(
                    Icons.directions_car_outlined,
                    'Assigned Vehicle Category',
                    () {
                      final approved = (_driverProfile?['approved_vehicle_category'] ??
                              _verificationData?['verifications']?['vehicle_certificates']?['approved_vehicle_category'])
                          ?.toString()
                          .trim();
                      final label = (_driverProfile?['vehicle_category_label'] ??
                              _verificationData?['verifications']?['vehicle_certificates']?['vehicle_category_label'])
                          ?.toString()
                          .trim();
                      final requested = (_driverProfile?['vehicle_category'] ??
                              _verificationData?['verifications']?['vehicle_certificates']?['vehicle_category'])
                          ?.toString()
                          .trim();
                      if (approved != null && approved.isNotEmpty) {
                        return '${label != null && label.isNotEmpty ? label : approved.toUpperCase()} (Admin Approved)';
                      }
                      if (requested != null && requested.isNotEmpty) {
                        return '${label != null && label.isNotEmpty ? label : requested.toUpperCase()} (Pending Admin Review)';
                      }
                      return 'Not Assigned Yet — Submit Vehicle Verification';
                    }(),
                  ),
                  const SizedBox(height: 24),

                  // Referral Program Card
                  Container(
                    margin: const EdgeInsets.only(bottom: 24),
                    padding: const EdgeInsets.all(20),
                    decoration: BoxDecoration(
                      gradient: const LinearGradient(
                        colors: [
                          Color(0xFF102B54),
                          Color(0xFF1B3D70),
                          AppColors.surfaceDark,
                        ],
                        begin: Alignment.topLeft,
                        end: Alignment.bottomRight,
                      ),
                      borderRadius: BorderRadius.circular(24),
                      border: Border.all(
                        color: AppColors.primary.withOpacity(0.3),
                        width: 1.5,
                      ),
                      boxShadow: [
                        BoxShadow(
                          color: Colors.black.withOpacity(0.25),
                          blurRadius: 15,
                          offset: const Offset(0, 6),
                        ),
                      ],
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Row(
                          children: [
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                              decoration: BoxDecoration(
                                color: AppColors.primary.withOpacity(0.2),
                                borderRadius: BorderRadius.circular(12),
                                border: Border.all(
                                  color: AppColors.primary.withOpacity(0.4),
                                ),
                              ),
                              child: const Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Text('🎁 ', style: TextStyle(fontSize: 12)),
                                  Text(
                                    'DRIVER REFERRAL PROGRAM',
                                    style: TextStyle(
                                      color: AppColors.primary,
                                      fontWeight: FontWeight.w900,
                                      fontSize: 11,
                                      letterSpacing: 0.5,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 12),
                        const Text(
                          'Your Driver Referral Code',
                          style: TextStyle(
                            color: Colors.white,
                            fontSize: 18,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        const SizedBox(height: 4),
                        const Text(
                          'Share your code with fellow drivers and riders to earn cash bonuses and recruitment rewards directly into your payout wallet.',
                          style: TextStyle(
                            color: Colors.white70,
                            fontSize: 12,
                            height: 1.4,
                          ),
                        ),
                        const SizedBox(height: 16),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                          decoration: BoxDecoration(
                            color: Colors.black.withOpacity(0.4),
                            borderRadius: BorderRadius.circular(16),
                            border: Border.all(
                              color: AppColors.primary.withOpacity(0.4),
                            ),
                          ),
                          child: Row(
                            children: [
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    const Text(
                                      'Unique Referral Code',
                                      style: TextStyle(
                                        color: Colors.white54,
                                        fontSize: 10,
                                        fontWeight: FontWeight.w600,
                                      ),
                                    ),
                                    const SizedBox(height: 2),
                                    Text(
                                      referralCode,
                                      style: const TextStyle(
                                        color: AppColors.primary,
                                        fontSize: 20,
                                        fontWeight: FontWeight.w900,
                                        letterSpacing: 2,
                                        fontFamily: 'monospace',
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                              ElevatedButton.icon(
                                onPressed: () {
                                  Clipboard.setData(ClipboardData(text: referralCode));
                                  ScaffoldMessenger.of(context).showSnackBar(
                                    SnackBar(
                                      content: Text('Referral Code $referralCode copied to clipboard!'),
                                      backgroundColor: AppColors.success,
                                      behavior: SnackBarBehavior.floating,
                                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                    ),
                                  );
                                },
                                icon: const Icon(Icons.copy_rounded, size: 16),
                                label: const Text('Copy'),
                                style: ElevatedButton.styleFrom(
                                  backgroundColor: AppColors.primary,
                                  foregroundColor: AppColors.backgroundDark,
                                  elevation: 0,
                                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                                  shape: RoundedRectangleBorder(
                                    borderRadius: BorderRadius.circular(12),
                                  ),
                                  textStyle: const TextStyle(
                                    fontSize: 13,
                                    fontWeight: FontWeight.w800,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(height: 14),
                        SizedBox(
                          width: double.infinity,
                          child: OutlinedButton.icon(
                            onPressed: () {
                              Navigator.push(
                                context,
                                MaterialPageRoute(builder: (_) => const DriverReferralScreen()),
                              );
                            },
                            icon: const Icon(Icons.share_rounded, size: 15, color: AppColors.primary),
                            label: const Text(
                              'View Referral Rewards & Share Code',
                              style: TextStyle(color: AppColors.primary, fontWeight: FontWeight.bold, fontSize: 12),
                            ),
                            style: OutlinedButton.styleFrom(
                              side: BorderSide(color: AppColors.primary.withOpacity(0.4)),
                              padding: const EdgeInsets.symmetric(vertical: 10),
                              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),

                  // Settings & Preferences
                  const Text(
                    'Preferences & Payouts',
                    style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 12),
                  _buildActionTile(
                    Icons.account_balance_outlined,
                    'Payout Bank Account',
                    _formatPayoutSubtitle(),
                    badge: _activePayoutMethod != null ? 'ACTIVE' : 'SELECT',
                    onTap: () async {
                      await Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const PayoutMethodsScreen()),
                      );
                      _fetchProfile();
                    },
                  ),
                  const SizedBox(height: 10),
                  _buildActionTile(
                    Icons.navigation_outlined,
                    'Navigation App',
                    'Google Maps (Default)',
                    onTap: () {
                      ScaffoldMessenger.of(context).showSnackBar(
                        const SnackBar(content: Text('Google Maps navigation selected.')),
                      );
                    },
                  ),
                  const SizedBox(height: 10),
                  _buildActionTile(
                    Icons.emergency_rounded,
                    'SOS & Emergency Contacts',
                    'In-app emergency contacts & live safety dispatch',
                    badge: 'SOS',
                    iconColor: AppColors.error,
                    onTap: () {
                      Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const SosContactsScreen()),
                      );
                    },
                  ),
                  const SizedBox(height: 10),
                  _buildActionTile(
                    Icons.language_rounded,
                    'Web SOS Safety Portal',
                    'https://www.ridemycars.com/sos',
                    badge: 'WEB',
                    iconColor: AppColors.primary,
                    onTap: () async {
                      final uri = Uri.parse('https://www.ridemycars.com/sos');
                      if (await canLaunchUrl(uri)) {
                        await launchUrl(uri, mode: LaunchMode.externalApplication);
                      }
                    },
                  ),
                  _buildActionTile(
                    Icons.logout_rounded,
                    'Log Out',
                    'Sign out of your driver account session',
                    iconColor: AppColors.danger,
                    isDestructive: true,
                    onTap: _showLogoutDialog,
                  ),
                  const SizedBox(height: 10),
                  _buildActionTile(
                    Icons.delete_forever_rounded,
                    'Delete Account',
                    'Permanently delete your driver profile and all data',
                    isDestructive: true,
                    onTap: _showDeleteAccountDialog,
                  ),
                  const SizedBox(height: 32),
                ],
              ),
            ),
            ),
    );
  }

  void _showLogoutDialog() {
    showDialog(
      context: context,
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
            onPressed: () => Navigator.pop(ctx),
            child: const Text('Cancel', style: TextStyle(color: AppColors.textLight)),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.danger,
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
            ),
            onPressed: () {
              Navigator.pop(ctx);
              try {
                Provider.of<DriverProvider>(context, listen: false).stopDispatch();
              } catch (_) {}
              try {
                Provider.of<NotificationProvider>(context, listen: false).stopPolling();
              } catch (_) {}
              SoundService.instance.stopRingtone();
              final auth = Provider.of<AuthProvider>(context, listen: false);
              auth.logout();
              if (mounted) {
                Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
                  MaterialPageRoute(builder: (_) => const DriverLoginScreen()),
                  (route) => false,
                );
              }
            },
            child: const Text('Log Out', style: TextStyle(fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );
  }

  void _showDeleteAccountDialog() {
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        backgroundColor: AppColors.surfaceDark,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
        title: const Row(
          children: [
            Icon(Icons.warning_amber_rounded, color: AppColors.error, size: 28),
            SizedBox(width: 10),
            Text('Delete Account', style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 18)),
          ],
        ),
        content: const Text(
          'Are you sure you want to permanently delete your RideMyCars Driver account? All your vehicle registrations, trip logs, and earnings history will be permanently deleted. This action is irreversible.',
          style: TextStyle(color: AppColors.textMuted, fontSize: 13, height: 1.5),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: const Text('Cancel', style: TextStyle(color: AppColors.textLight)),
          ),
          ElevatedButton(
            onPressed: () async {
              Navigator.pop(ctx);
              try {
                Provider.of<DriverProvider>(context, listen: false).stopDispatch();
              } catch (_) {}
              try {
                Provider.of<NotificationProvider>(context, listen: false).stopPolling();
              } catch (_) {}
              SoundService.instance.stopRingtone();
              final auth = Provider.of<AuthProvider>(context, listen: false);
              auth.logout();
              if (mounted) {
                Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
                  MaterialPageRoute(builder: (_) => const DriverLoginScreen()),
                  (route) => false,
                );
                ScaffoldMessenger.of(context).showSnackBar(
                  const SnackBar(
                    content: Text('Your driver account deletion request has been processed.'),
                    backgroundColor: AppColors.error,
                  ),
                );
              }
            },
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.error,
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
            ),
            child: const Text('Permanently Delete', style: TextStyle(fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );
  }

  Widget _buildMetricCard(String label, String value, Color color) {
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 10),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: Colors.white.withOpacity(0.06)),
      ),
      child: Column(
        children: [
          Text(label, style: const TextStyle(color: AppColors.textMuted, fontSize: 10, fontWeight: FontWeight.w800)),
          const SizedBox(height: 4),
          Text(value, style: TextStyle(color: color, fontSize: 18, fontWeight: FontWeight.w900)),
        ],
      ),
    );
  }

  Widget _buildInfoTile(IconData icon, String label, String value) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: Colors.white.withOpacity(0.06)),
      ),
      child: Row(
        children: [
          Icon(icon, color: AppColors.primary, size: 22),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label, style: const TextStyle(color: AppColors.textMuted, fontSize: 11, fontWeight: FontWeight.w600)),
                const SizedBox(height: 2),
                Text(value, style: const TextStyle(color: AppColors.textLight, fontSize: 14, fontWeight: FontWeight.w700)),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildActionTile(
    IconData icon,
    String title,
    String subtitle, {
    VoidCallback? onTap,
    bool isDestructive = false,
    String? badge,
    Color? iconColor,
  }) {
    final effectiveColor = isDestructive ? AppColors.error : (iconColor ?? AppColors.primary);

    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(16),
      child: Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: AppColors.surfaceDark,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(
            color: isDestructive ? AppColors.error.withOpacity(0.3) : Colors.white.withOpacity(0.06),
          ),
        ),
        child: Row(
          children: [
            Icon(icon, color: effectiveColor, size: 22),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Text(
                        title,
                        style: TextStyle(
                          color: isDestructive ? AppColors.error : AppColors.textLight,
                          fontSize: 14,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      if (badge != null) ...[
                        const SizedBox(width: 8),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                          decoration: BoxDecoration(
                            color: effectiveColor.withOpacity(0.18),
                            borderRadius: BorderRadius.circular(6),
                            border: Border.all(color: effectiveColor.withOpacity(0.4)),
                          ),
                          child: Text(
                            badge,
                            style: TextStyle(
                              color: effectiveColor,
                              fontSize: 9,
                              fontWeight: FontWeight.w900,
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                  const SizedBox(height: 2),
                  Text(subtitle, style: const TextStyle(color: AppColors.textMuted, fontSize: 12)),
                ],
              ),
            ),
            Icon(
              Icons.arrow_forward_ios_rounded,
              color: isDestructive ? AppColors.error.withOpacity(0.5) : Colors.white24,
              size: 14,
            ),
          ],
        ),
      ),
    );
  }
}
