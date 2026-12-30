#include "DigitalModeSstv.h"

#include <algorithm>
#include <cmath>
#include <stdexcept>

namespace LatryDigital {

std::vector<float> encodeRobot36(
    const std::vector<uint8_t>& rgb)
{
    constexpr int W = Robot36Width;
    constexpr int H = Robot36Height;
    constexpr int Rate = 16000;
    constexpr double Pi = 3.14159265358979323846;

    if (rgb.size() != W * H * 3)
        throw std::invalid_argument("Robot36 requires RGB 320x240");

    std::vector<float> pcm;
    pcm.reserve(590560);

    uint64_t elapsedUs = 0;
    double phase = 0.0;

    auto tone = [&](double hz, uint32_t us) {
        elapsedUs += us;

        const uint64_t target =
            (elapsedUs * Rate + 500000) / 1000000;

        const double step = 2.0 * Pi * hz / Rate;

        while (pcm.size() < target) {
            pcm.push_back(
                static_cast<float>(0.6 * std::sin(phase)));

            phase += step;

            if (phase >= 2.0 * Pi)
                phase -= 2.0 * Pi;
        }
    };

    auto video = [&](double value, uint32_t us) {
        value = std::clamp(value, 0.0, 255.0);
        tone(1500.0 + value * 800.0 / 255.0, us);
    };

    auto component = [&](int x, int y, int c) {
        const size_t p = (y * W + x) * 3;

        const double r = rgb[p];
        const double g = rgb[p + 1];
        const double b = rgb[p + 2];

        if (c == 0)
            return 16.0 + (65.738*r + 129.057*g + 25.064*b)/256.0;

        if (c == 1)
            return 128.0 + (112.439*r - 94.154*g - 18.285*b)/256.0;

        return 128.0 + (-37.945*r - 74.494*g + 112.439*b)/256.0;
    };

    // Calibration and VIS header
    tone(1900, 300000);
    tone(1200, 10000);
    tone(1900, 300000);
    tone(1200, 30000);

    constexpr int VIS = 8;
    int parity = 0;

    for (int i = 0; i < 7; ++i) {
        const int bit = (VIS >> i) & 1;
        parity ^= bit;
        tone(bit ? 1100 : 1300, 30000);
    }

    tone(parity ? 1100 : 1300, 30000);
    tone(1200, 30000);

    // Robot36: 240 lines, 150ms per line
    for (int y = 0; y < H; ++y) {
        tone(1200, 9000);
        tone(1500, 3000);

        // 88ms luminance
        for (int x = 0; x < W; ++x)
            video(component(x, y, 0), 275);

        const bool even = (y % 2 == 0);

        tone(even ? 1500 : 2300, 4500);
        tone(1900, 1500);

        // 44ms chrominance, averaged over 2x2 pixels
        const int channel = even ? 1 : 2;
        const int y0 = y & ~1;

        for (int x = 0; x < W; x += 2) {
            const double value = (
                component(x,     y0,     channel) +
                component(x + 1, y0,     channel) +
                component(x,     y0 + 1, channel) +
                component(x + 1, y0 + 1, channel)
            ) / 4.0;

            video(value, 275);
        }
    }

    return pcm;
}

}
