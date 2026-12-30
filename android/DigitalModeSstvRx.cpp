#include "DigitalModeSstvRx.h"
#include <algorithm>
#include <cmath>

namespace LatryDigital {

namespace {

constexpr int Rate = 16000;
constexpr int W = Robot36Width;
constexpr int H = Robot36Height;
constexpr int Bit = 480;
constexpr int Line = 2400;

constexpr double Pi = 3.14159265358979323846;

double frequency(
    const std::vector<float>& pcm,
    int pos, int radius = 3)
{
    if (pos-radius-1 < 0 ||
        pos+radius+1 >= static_cast<int>(pcm.size()))
        return -1;

    double numerator = 0;
    double denominator = 0;

    for (int i = pos-radius; i <= pos+radius; ++i) {
        const double x = pcm[i];

        numerator += x*(pcm[i-1]+pcm[i+1]);
        denominator += 2*x*x;
    }

    if (denominator < 1e-5)
        return -1;

    return std::acos(
        std::clamp(numerator/denominator,-1.0,1.0)
    ) * Rate/(2*Pi);
}

double meanFrequency(
    const std::vector<float>& pcm,
    int center, int half)
{
    double sum = 0;
    int count = 0;

    for (int p = center-half; p <= center+half; p += 8) {
        const double f = frequency(pcm,p,5);

        if (f >= 0) {
            sum += f;
            ++count;
        }
    }

    return count ? sum/count : -1;
}

bool near(double f, double center, double tolerance=100)
{
    return f >= 0 &&
           std::abs(f-center) <= tolerance;
}

int visStart(const std::vector<float>& pcm)
{
    int leader = 0;

    for (int p = 16;
         p+10*Bit+160 < static_cast<int>(pcm.size());
         p += 16) {

        const double f = frequency(pcm,p,8);

        if (near(f,1900,100)) {
            ++leader;
            continue;
        }

        if (leader >= 240 &&
            near(meanFrequency(pcm,p+Bit/2,80),1200)) {

            int vis = 0;
            int parity = 0;
            bool valid = true;

            for (int i = 0; i < 8; ++i) {
                double b = meanFrequency(
                    pcm,p+(i+1)*Bit+Bit/2,80);

                int bit;

                if (near(b,1100,85))
                    bit = 1;
                else if (near(b,1300,85))
                    bit = 0;
                else {
                    valid = false;
                    break;
                }

                parity ^= bit;

                if (i < 7)
                    vis |= bit << i;
            }

            if (valid && vis == 8 && parity == 0 &&
                near(meanFrequency(
                    pcm,p+9*Bit+Bit/2,80),1200))
                return p+10*Bit;
        }

        leader = 0;
    }

    return -1;
}

int synchronize(
    const std::vector<float>& pcm,
    int expected)
{
    int best = -1;
    double score = 1e9;

    for (int d = -80; d <= 80; ++d) {
        const int end = expected+144+d;

        const double sync = frequency(pcm,end-8,4);
        const double porch = frequency(pcm,end+8,3);

        if (!near(sync,1200,110) ||
            !near(porch,1500,130))
            continue;

        const double middle =
            meanFrequency(pcm,end-64,24);

        if (!near(middle,1200,100))
            continue;

        const double v =
            std::abs(sync-1200) +
            std::abs(porch-1500) +
            std::abs(middle-1200)*0.5 +
            std::abs(d)*0.5;

        if (v < score) {
            score = v;
            best = expected+d;
        }
    }

    return best;
}

double video(
    const std::vector<float>& pcm,
    double position,
    double fallback,
    int& invalid)
{
    const double f = frequency(
        pcm,static_cast<int>(std::lround(position)),2);

    if (f < 1350 || f > 2500) {
        ++invalid;
        return fallback;
    }

    return std::clamp(
        (f-1500.0)*255.0/800.0,0.0,255.0);
}

uint8_t pixel(double v)
{
    return static_cast<uint8_t>(
        std::lround(std::clamp(v,0.0,255.0)));
}

}

std::optional<Robot36ReceivedImage>
decodeRobot36(const std::vector<float>& pcm)
{
    int expected = visStart(pcm);

    if (expected < 0)
        return std::nullopt;

    Robot36ReceivedImage result;

    std::vector<float> yuvY(W*H,16.0f);
    std::vector<float> cb(W*H/4,128.0f);
    std::vector<float> cr(W*H/4,128.0f);

    result.rgb.resize(W*H*3);

    for (int y = 0; y < H; ++y) {

        if (expected+Line-80 >
            static_cast<int>(pcm.size()))
            break;

        int line = synchronize(pcm,expected);

        if (line >= 0)
            ++result.synchronizedLines;
        else
            line = expected;

        if (line+Line >
            static_cast<int>(pcm.size()))
            break;

        for (int x = 0; x < W; ++x)
            yuvY[y*W+x] = video(
                pcm,line+192+(x+0.5)*4.4,
                16,result.invalidPixels);

        auto& chroma = y%2 == 0 ? cr : cb;

        for (int x = 0; x < W/2; ++x)
            chroma[(y/2)*(W/2)+x] = video(
                pcm,line+1696+(x+0.5)*4.4,
                128,result.invalidPixels);

        ++result.decodedLines;
        expected = line+Line;
    }

    for (int y = 0; y < H; ++y) {
        for (int x = 0; x < W; ++x) {

            const double Y =
                1.164*(yuvY[y*W+x]-16.0);

            const double Cb =
                cb[(y/2)*(W/2)+x/2]-128.0;

            const double Cr =
                cr[(y/2)*(W/2)+x/2]-128.0;

            const size_t p = (y*W+x)*3;

            result.rgb[p] =
                pixel(Y+1.596*Cr);

            result.rgb[p+1] =
                pixel(Y-0.392*Cb-0.813*Cr);

            result.rgb[p+2] =
                pixel(Y+2.017*Cb);
        }
    }

    return result;
}

}
